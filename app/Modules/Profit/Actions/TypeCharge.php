<?php

namespace App\Modules\Profit\Actions;

use App\Modules\Orders\Actions\History;
use App\Modules\Orders\Models\Order;
use App\Modules\Profit\Models\OrderCost;
use Illuminate\Support\Facades\DB;

/** A person says what the courier took. It counts more than the courier's first word and less than a payout. */
final class TypeCharge
{
    /** @param list<int> $orderIds */
    public function __invoke(array $orderIds, int $amount): int
    {
        return DB::transaction(function () use ($orderIds, $amount): int {
            // One after the other, always in the same order.
            $orders = Order::query()->whereIn('state', ['sent', 'delivered', 'returned'])->whereKey($orderIds)->orderBy('id')->lockForUpdate()->get();
            foreach ($orders as $order) {
                OrderCost::query()->updateOrCreate(['order_id' => $order->id, 'source' => 'person'], ['amount' => $amount, 'by_name' => History::person()]);
                History::add($order, 'charge');
            }

            return $orders->count();
        });
    }
}
