<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Shops\Models\Member;

/** Writes one line into the story of an order. The database adds who and when. */
final class History
{
    public static function add(Order $order, string $kind, ?string $note = null): void
    {
        OrderEvent::query()->create(['order_id' => $order->id, 'kind' => $kind, 'note' => $note, 'by_name' => self::person()]);
    }

    public static function person(): ?string
    {
        $seat = request()->attributes->get('member');

        return $seat instanceof Member ? $seat->name : null;
    }
}
