<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Advance;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Coupon;
use App\Modules\Orders\Models\Customer;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderLine;
use App\Modules\Orders\Models\UnfinishedOrder;
use App\Modules\Orders\OrderRefused;
use App\Modules\Orders\Quote;
use App\Modules\Orders\StaffOrder;
use App\Modules\Plans\Room;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Stock\StockBook;
use App\Modules\Stock\StockRefused;
use App\Support\Audit\AuditLog;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/** An order written by the seller: a new one, or a change the buyer asked for on the phone. */
final class WriteOrder
{
    public function __construct(private readonly StockBook $stock, private readonly AuditLog $audit) {}

    /**
     * It may be saved without stock. Only confirming needs the goods.
     *
     * @param  'hand'|'message'  $source
     *
     * @throws OrderRefused
     */
    public function take(StaffOrder $typed, string $source, string $onceKey): Order
    {
        return DB::transaction(function () use ($typed, $source, $onceKey): Order {
            PlaceOrder::alone($onceKey);

            $before = Order::withBinned()->where('once_key', $onceKey)->first();
            if ($before !== null) {
                return $this->isThis($before, $typed) ? $before : throw new OrderRefused('twice', number: $before->number);
            }

            if (Room::shut()) {
                throw new OrderRefused('plan');
            }

            $variants = $this->variants($typed);
            $money = $this->money($typed, $variants);
            $order = Order::query()->create([
                'token' => bin2hex(random_bytes(16)), 'once_key' => $onceKey, 'source' => $source,
                ...$this->buyer($typed), ...$money, 'asked_advance' => Advance::ofAll(ShopFront::mine(), $typed->buyer->area, $money['total']),
            ])->refresh();
            foreach ($typed->basket->lines as $id => $pieces) {
                $this->addLine($order, $variants->findOrFail($id), $pieces);
            }

            History::add($order, 'written');
            UnfinishedOrder::query()->where('once_key', $onceKey)->orWhere('phone', $order->phone)->delete();

            return $order;
        });
    }

    /**
     * @param  int  $seen  the version the person had on the page
     *
     * @throws OrderRefused
     */
    public function change(int $orderId, int $seen, StaffOrder $typed): Order
    {
        return OrderRefused::whenWithCourier(fn () => DB::transaction(function () use ($orderId, $seen, $typed): Order {
            $order = Order::query()->with('lines')->lockForUpdate()->findOrFail($orderId);

            if ($order->version !== $seen) {
                throw new OrderRefused('old_page');
            }
            if (! $order->state->isOpen()) {
                throw new OrderRefused('step');
            }

            $variants = $this->variants($typed, $order);
            $money = $this->money($typed, $variants, $order);
            if ($money['total'] < $order->paid) {
                throw new OrderRefused('paid');
            }

            $before = ['pieces' => $order->pieces(), 'total' => $order->total];
            $held = $order->state === OrderState::Confirmed && $before['pieces'] !== $typed->basket->lines;
            $ref = ['order', $order->id];
            if ($held) {
                $this->stock->release($ref);
            }

            $order->lines->whereNotIn('variant_id', array_keys($typed->basket->lines))->each->delete();
            foreach ($typed->basket->lines as $id => $pieces) {
                $line = $order->lines->firstWhere('variant_id', $id);
                $line === null ? $this->addLine($order, $variants->findOrFail($id), $pieces) : $line->update(['quantity' => $pieces]);
            }
            $order->update([...$this->buyer($typed), ...$money, 'asked_advance' => $this->askedNow($order, $typed->buyer->area, $money['total'])]);

            if ($held) {
                try {
                    $this->stock->hold($ref, $typed->basket->lines);
                } catch (StockRefused $e) {
                    throw new OrderRefused('short', $e->variantId);
                }
            }

            History::add($order, 'changed');
            $this->audit->write('order.changed', $order, $before, ['pieces' => $typed->basket->lines, 'total' => $money['total']]);

            return $order->refresh();
        }, 3));
    }

    /** A sum that came from the rule for everybody goes with the order. One that somebody has asked for stays. */
    private function askedNow(Order $order, string $area, int $total): int
    {
        $front = ShopFront::mine();
        $byRule = $order->asked_advance > 0 && $order->asked_advance === Advance::ofAll($front, (string) $order->getRawOriginal('area'), (int) $order->getRawOriginal('total'));

        return $byRule ? Advance::ofAll($front, $area, $total) : min($order->asked_advance, $total);
    }

    /** The same page sent twice says the same. Anything else is another order, and must not vanish. */
    private function isThis(Order $order, StaffOrder $typed): bool
    {
        $buyer = $typed->buyer;
        $pieces = $order->pieces();
        $wanted = $typed->basket->lines;
        ksort($pieces);
        ksort($wanted);

        return [$order->name, $order->phone, $order->phone2, $order->address, $order->area, (string) $order->note, $order->lowered, $order->total, $pieces]
            === [$buyer->name, $buyer->phone, $buyer->phone2, $buyer->address, $buyer->area, (string) $buyer->note, $typed->lowered, $typed->seenTotal, $wanted];
    }

    /** @return array<string, mixed> */
    private function buyer(StaffOrder $typed): array
    {
        $buyer = $typed->buyer;

        return [
            'customer_id' => Customer::keep($buyer), 'name' => $buyer->name, 'phone' => $buyer->phone, 'phone2' => $buyer->phone2,
            'address' => $buyer->address, 'area' => $buyer->area, 'note' => $buyer->note,
        ];
    }

    /**
     * Everything on the order must be on sale, except what was already agreed.
     *
     * @return Collection<int, Variant>
     */
    private function variants(StaffOrder $typed, ?Order $order = null): Collection
    {
        $ids = array_keys($typed->basket->lines);
        $agreed = $order?->lines->pluck('variant_id')->all() ?? [];
        $variants = Variant::query()->with('product.photos')->whereKey($ids)
            ->where(fn ($query) => $query->whereKey($agreed)
                ->orWhere(fn ($sold) => $sold->where('active', true)->whereHas('product', fn ($product) => $product->where('status', 'live'))))
            ->get();

        if ($ids === [] || $variants->count() !== count($ids)) {
            throw new OrderRefused('basket');
        }

        return $variants;
    }

    /**
     * @param  Collection<int, Variant>  $variants
     * @return array{subtotal: int, discount: int, lowered: int, delivery: int, total: int}
     */
    private function money(StaffOrder $typed, Collection $variants, ?Order $order = null): array
    {
        $subtotal = 0;
        foreach ($typed->basket->lines as $id => $pieces) {
            // The price that was agreed stays, whatever the product costs today.
            $agreed = $order?->lines->firstWhere('variant_id', $id)?->price;
            $variant = $variants->findOrFail($id);
            $subtotal += $pieces * ($agreed ?? $variant->offer_price ?? $variant->price);
        }

        $coupon = $order?->coupon_id === null ? null : Coupon::query()->find($order->coupon_id);
        $discount = $coupon !== null && $subtotal >= $coupon->least_total ? $coupon->takesOff($subtotal) : 0;
        if ($typed->lowered > $subtotal - $discount) {
            throw new OrderRefused('lowered');
        }

        $goods = $subtotal - $discount - $typed->lowered;
        $delivery = $typed->delivery ?? Quote::charge(ShopFront::mine(), $typed->buyer->area, $goods) ?? throw new OrderRefused('delivery');
        if ($goods + $delivery !== $typed->seenTotal) {
            throw new OrderRefused('changed');
        }

        return ['subtotal' => $subtotal, 'discount' => $discount, 'lowered' => $typed->lowered, 'delivery' => $delivery, 'total' => $goods + $delivery];
    }

    private function addLine(Order $order, Variant $variant, int $pieces): void
    {
        OrderLine::query()->create([
            'order_id' => $order->id, 'variant_id' => $variant->id,
            'name' => $variant->product->name, 'label' => $variant->label(),
            'photo' => $variant->product->photos->first()?->path,
            'price' => $variant->offer_price ?? $variant->price, 'quantity' => $pieces,
        ]);
    }
}
