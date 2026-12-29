<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Models\Coupon;
use App\Modules\Orders\Models\Customer;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderLine;
use App\Modules\Orders\Models\UnfinishedOrder;
use App\Modules\Orders\OrderRefused;
use App\Modules\Orders\Quote;
use App\Modules\Shopfront\Models\LandingPage;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Models\Shop;
use App\Support\Counter;
use App\Support\Network;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Facades\DB;

/** Turns a checkout page into an order, once. */
final class PlaceOrder
{
    private const HOUR = 3600;

    private const PER_PHONE = 6;

    // High, because a mobile network puts many people behind one address.
    private const PER_ADDRESS = 60;

    public function __construct(private readonly Tenant $tenant) {}

    /**
     * @param  int  $seenTotal  the sum the buyer saw when tapping the button
     *
     * @throws OrderRefused
     */
    public function __invoke(Basket $basket, Buyer $buyer, string $onceKey, int $seenTotal, ?string $code = null, ?int $landingId = null): Order
    {
        return DB::transaction(function () use ($basket, $buyer, $onceKey, $seenTotal, $code, $landingId): Order {
            // The same page sent twice at the same moment: the second one waits
            // here, and then finds the order that the first one made.
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', [$onceKey]);

            return $this->madeBefore($onceKey) ?? $this->save($basket, $buyer, $onceKey, $seenTotal, $code, $landingId);
        });
    }

    private function save(Basket $basket, Buyer $buyer, string $onceKey, int $seenTotal, ?string $code, ?int $landingId): Order
    {
        $shop = Shop::query()->whereKey($this->tenant->requireShopId())->firstOrFail();
        $front = ShopFront::mine();

        if ($shop->status !== 'live' || ! $front->delivers()) {
            throw new OrderRefused('closed');
        }

        $quote = Quote::make($basket, $front, $buyer->area, $code);

        if ($quote->hasProblem()) {
            throw new OrderRefused('basket');
        }
        if ($quote->couponProblem !== null) {
            throw new OrderRefused('coupon');
        }
        if ($quote->total() !== $seenTotal) {
            throw new OrderRefused('changed');
        }

        // Counted here, so a buyer who only has to correct something loses nothing.
        $this->notTooMany($buyer->phone);

        // The last use of a coupon goes to one order: the row is changed only while it is free.
        if ($quote->coupon !== null && Coupon::query()->usable()->whereKey($quote->coupon->id)->increment('used') !== 1) {
            throw new OrderRefused('coupon');
        }

        $landing = $landingId === null ? null : LandingPage::query()->whereKey($landingId)->value('id');

        $order = Order::query()->create([
            'token' => bin2hex(random_bytes(16)),
            'once_key' => $onceKey,
            'customer_id' => $this->customer($buyer),
            'name' => $buyer->name, 'phone' => $buyer->phone, 'address' => $buyer->address,
            'area' => $buyer->area, 'note' => $buyer->note,
            'subtotal' => $quote->subtotal, 'discount' => $quote->discount,
            'delivery' => (int) $quote->delivery, 'total' => $quote->total(),
            'coupon_id' => $quote->coupon?->id, 'coupon_code' => $quote->coupon?->code,
            'source' => $landing === null ? 'shop' : 'landing', 'landing_page_id' => $landing,
        ])->refresh();

        foreach ($quote->lines as $line) {
            OrderLine::query()->create([
                'order_id' => $order->id, 'variant_id' => $line->variant->id,
                'name' => $line->variant->product->name, 'label' => $line->variant->label(),
                'photo' => $line->variant->product->photos->first()?->path,
                'price' => $line->price, 'quantity' => $line->quantity,
            ]);
        }

        OrderEvent::query()->create(['order_id' => $order->id, 'kind' => 'placed']);
        UnfinishedOrder::query()->where('once_key', $onceKey)->delete();

        return $order;
    }

    /** One row per phone. The newest name wins. */
    private function customer(Buyer $buyer): int
    {
        Customer::query()->upsert(
            [['shop_id' => $this->tenant->requireShopId(), 'phone' => $buyer->phone, 'name' => $buyer->name]],
            ['shop_id', 'phone'], ['name', 'updated_at'],
        );

        return (int) Customer::query()->where('phone', $buyer->phone)->value('id');
    }

    private function madeBefore(string $onceKey): ?Order
    {
        return Order::query()->where('once_key', $onceKey)->first();
    }

    private function notTooMany(string $phone): void
    {
        $shop = $this->tenant->requireShopId();

        if (Counter::hit("orders:$shop:phone:$phone", self::HOUR) > self::PER_PHONE
            || Counter::hit("orders:$shop:from:".Network::of((string) request()->ip()), self::HOUR) > self::PER_ADDRESS) {
            throw new OrderRefused('busy');
        }
    }
}
