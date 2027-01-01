<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Models\Customer;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderLine;
use App\Modules\Orders\Models\UnfinishedOrder;
use App\Modules\Orders\OrderRefused;
use App\Modules\Plans\Room;
use Illuminate\Support\Facades\DB;

/** An order that the buyer made in another shop of the same seller. The prices are those that the buyer saw there. */
final class BringOrder
{
    private const MOST_DELIVERY = 1_000_000;

    /** Their lines are rounded one by one, so together they can be a little less than their total. */
    private const ROUNDING = 100;

    /**
     * It may be saved without stock. Only confirming needs the goods.
     *
     * @param  non-empty-array<int, array{pieces: int, sum: int}>  $goods  by variant
     * @param  int  $total  what the buyer pays, to the last poisha
     *
     * @throws OrderRefused
     */
    public function __invoke(Buyer $buyer, array $goods, int $delivery, int $total, string $onceKey): Order
    {
        return DB::transaction(function () use ($buyer, $goods, $delivery, $total, $onceKey): Order {
            PlaceOrder::alone($onceKey);
            $before = Order::withBinned()->where('once_key', $onceKey)->where('source', 'woo')->first();
            if ($before !== null) {
                return $before;
            }
            if (Room::shut()) {
                throw new OrderRefused('plan');
            }
            $variants = Variant::query()->with('product.photos')->whereKey(array_keys($goods))->get();
            if ($variants->count() !== count($goods)) {
                throw new OrderRefused('basket');
            }

            // Three for 100 taka cannot be written as one price. So a piece is rounded up, and what is too much is taken off below.
            $prices = array_map(fn (array $one) => intdiv($one['sum'] + $one['pieces'] - 1, $one['pieces']), $goods);
            $subtotal = array_sum(array_map(fn (array $one, int $price) => $one['pieces'] * $price, $goods, $prices));
            $lowered = $subtotal + $delivery - $total;
            if ($lowered < 0 && $lowered >= -self::ROUNDING) {
                [$delivery, $lowered] = [$delivery - $lowered, 0];
            }
            if ($lowered < 0 || $lowered > $subtotal || $delivery > self::MOST_DELIVERY) {
                throw new OrderRefused('changed');
            }

            $order = Order::query()->create([
                'token' => bin2hex(random_bytes(16)), 'once_key' => $onceKey, 'source' => 'woo', 'customer_id' => Customer::keep($buyer),
                'name' => $buyer->name, 'phone' => $buyer->phone, 'phone2' => $buyer->phone2, 'address' => $buyer->address, 'area' => $buyer->area, 'note' => $buyer->note,
                'subtotal' => $subtotal, 'discount' => 0, 'lowered' => $lowered, 'delivery' => $delivery, 'total' => $total,
            ])->refresh();
            foreach ($variants as $variant) {
                OrderLine::query()->create([
                    'order_id' => $order->id, 'variant_id' => $variant->id, 'name' => $variant->product->name, 'label' => $variant->label(),
                    'photo' => $variant->product->photos->first()?->path, 'price' => $prices[$variant->id], 'quantity' => $goods[$variant->id]['pieces'],
                ]);
            }
            OrderEvent::query()->create(['order_id' => $order->id, 'kind' => 'placed']);
            UnfinishedOrder::query()->where('phone', $buyer->phone)->delete();

            return $order;
        });
    }
}
