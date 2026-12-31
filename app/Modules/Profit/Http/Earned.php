<?php

namespace App\Modules\Profit\Http;

use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Profit\Facts;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;

/** What one order leaves, for the page of the order. Only for people who may see cost prices. */
final class Earned
{
    /** @return array{sales: int, goods: int|null, charge: int|null, source: string|null, pay: int, left: int|null, sure: bool, kept: bool}|null */
    public static function of(Order $order, Member $person): ?array
    {
        if (! $person->may(Permission::Costs) || ! in_array($order->state, [OrderState::Sent, OrderState::Delivered, OrderState::Returned], true)) {
            return null;
        }
        $known = app(Facts::class)->order($order->id);
        if ($known === null) {
            return null;
        }
        // Goods that came back cost nothing yet; only the courier has to be paid. When their price is not
        // known, a sale that was turned round is not known either, and the month leaves it out as well.
        $goods = match (true) {
            (bool) $known->refused => 0,
            $known->cost === null => null,
            default => $known->back ? 0 : (int) $known->cost,
        };
        $charge = $known->charge === null ? null : (int) $known->charge;
        $sales = match (true) {
            (bool) $known->refused => $order->paid,
            default => $known->back ? 0 : (int) $known->total,
        };

        return [
            'sales' => $sales, 'goods' => $goods, 'charge' => $charge, 'source' => $known->source, 'pay' => (int) $known->pay,
            'left' => $goods === null || $charge === null ? null : $sales - $goods - $charge - (int) $known->pay, 'sure' => $order->state !== OrderState::Sent, 'kept' => $known->refused && $order->paid > 0,
        ];
    }
}
