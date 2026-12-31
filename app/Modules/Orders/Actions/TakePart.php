<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Couriers\Models\Parcel;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\OrderRefused;
use Illuminate\Support\Facades\DB;

/**
 * The buyer kept some pieces and gave the rest back at the door. The order is delivered,
 * for what stayed and for the money that was taken. The rest waits to be looked at, like
 * every parcel that comes back.
 */
final class TakePart
{
    /**
     * @param  array<int, int>  $back  variant id => pieces that came back
     * @param  int  $took  what the rider took at the door
     * @param  int  $seen  the version the person had on the page
     *
     * @throws OrderRefused
     */
    public function __invoke(int $orderId, array $back, int $took, int $seen): Order
    {
        return DB::transaction(function () use ($orderId, $back, $took, $seen): Order {
            $order = Order::query()->with('lines')->lockForUpdate()->findOrFail($orderId);
            if ($order->version !== $seen) {
                throw new OrderRefused('old_page');
            }
            $from = $order->state;
            if (! in_array($from, [OrderState::Sent, OrderState::Delivered], true) || $order->came_back !== null) {
                throw new OrderRefused('step');
            }

            $sent = $order->pieces();
            $back = array_filter($back, fn (int $pieces) => $pieces !== 0);
            foreach ($back as $id => $pieces) {
                if ($pieces < 0 || $pieces > ($sent[$id] ?? 0)) {
                    throw new OrderRefused('part_pieces');
                }
            }
            // Nothing back is a delivery, and everything back is a return.
            if ($back === [] || array_sum($back) >= array_sum($sent)) {
                throw new OrderRefused('part_pieces');
            }
            if ($took < 0 || $took > self::asked($order)) {
                throw new OrderRefused('part_money');
            }

            // The database makes the total out of it: what was paid before and what the rider took.
            $order->update(['state' => OrderState::Delivered, 'came_back' => $back, 'took' => $took]);
            if ($from === OrderState::Sent) {
                History::add($order, OrderState::Delivered->value);
            }
            History::add($order, 'part');

            return $order->refresh();
        }, 3);
    }

    /** What the rider was sent for. The parcel knows it, also when an advance was given back since. */
    public static function asked(Order $order): int
    {
        $told = Parcel::query()->alive()->where('order_id', $order->id)->where('state', 'booked')->latest('id')->value('collect');

        return $told === null ? $order->toCollect() : min((int) $told, $order->toCollect());
    }
}
