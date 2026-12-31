<?php

namespace App\Modules\Orders;

use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Shopfront\Models\ShopFront;

/** The owner's two rules for asking for money before the parcel leaves: what everybody pays, and what weak buyers pay. */
final class Advance
{
    /** What is still to be asked in poisha. Zero when no rule touches this buyer. */
    public static function due(Order $order, ShopFront $front, BuyerHistory $history): int
    {
        if ($order->state !== OrderState::New) {
            return 0;
        }
        $weak = $front->advance_on && $history->isUnder($front->advance_under, $front->advance_after);

        return max(0, max(self::ofAll($front, $order->area, $order->total), $weak ? min(self::delivery($front, $order->area), $order->total) : 0) - $order->paid);
    }

    /** What the rule for everybody asks of an order over this sum, whoever the buyer is. In whole taka: nobody can send a few poisha. */
    public static function ofAll(ShopFront $front, string $area, int $total): int
    {
        $sum = match ($front->ahead) {
            'delivery' => self::delivery($front, $area),
            'sum' => (int) $front->ahead_amount,
            'percent' => intdiv($total * (int) $front->ahead_amount + 9_999, 10_000) * 100,
            'all' => $total,
            default => 0,
        };

        return min($sum, $total);
    }

    /** The usual charge, also when delivery is free this time: the risk is the same. */
    private static function delivery(ShopFront $front, string $area): int
    {
        return (int) ($area === 'dhaka' ? $front->delivery_dhaka : $front->delivery_outside);
    }
}
