<?php

namespace App\Modules\Orders;

use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Shopfront\Models\ShopFront;

/** The owner's rule for asking the delivery charge before the parcel is made. */
final class Advance
{
    /** What is still to be asked in poisha. Zero when the rule is off or does not touch this buyer. */
    public static function due(Order $order, ShopFront $front, BuyerHistory $history): int
    {
        if ($order->state !== OrderState::New || ! $front->advance_on || ! $history->isUnder($front->advance_under, $front->advance_after)) {
            return 0;
        }

        // The usual charge, also when delivery is free this time: the risk is the same.
        $charge = $order->area === 'dhaka' ? $front->delivery_dhaka : $front->delivery_outside;

        return max(0, min((int) $charge, $order->total) - $order->paid);
    }
}
