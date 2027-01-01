<?php

namespace App\Modules\Payments;

use App\Modules\Couriers\Models\Parcel;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\PayClaim;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Shops\Models\Shop;

/** Whether an order takes money from a buyer right now. Asked before the buyer leaves, and once more before the money is taken. */
final class Taking
{
    /** The smallest payment, in poisha. */
    public const LEAST = 100;

    /** Money of the buyer may be there already, and nobody has said so yet. */
    public static function isBeingLookedAt(Order $order): bool
    {
        return PayClaim::waiting()->where('order_id', $order->id)->exists()
            || PayTry::query()->where('order_id', $order->id)->whereIn('state', ['paying', 'unsure'])->exists()
            // The money is there and has no place on the order yet.
            || PayTry::withoutPlace()->where('order_id', $order->id)->exists();
    }

    /** @return 'closed'|'amount'|'parcel'|'open'|null */
    public static function not(?Order $order, int $amount): ?string
    {
        return match (true) {
            $order === null, ! in_array($order->state, [OrderState::New, OrderState::Confirmed, OrderState::Packed], true),
            Shop::query()->whereKey($order->shop_id)->value('status') === 'closed' => 'closed',
            // The rider was already told what to collect.
            Parcel::query()->alive()->where('order_id', $order->id)->exists() => 'parcel',
            PayTry::query()->where('order_id', $order->id)->whereIn('state', ['paying', 'unsure'])->exists() => 'open',
            // Paid already, and not on the order: only just now, or because a person has to decide.
            PayTry::withoutPlace()->where('order_id', $order->id)->exists() => 'open',
            // Nobody has looked yet whether what was sent has come.
            PayClaim::waiting()->where('order_id', $order->id)->exists() => 'open',
            $amount < self::LEAST, $order->paid + $amount > $order->total => 'amount',
            default => null,
        };
    }
}
