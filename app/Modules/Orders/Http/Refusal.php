<?php

namespace App\Modules\Orders\Http;

use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\OrderRefused;
use App\Modules\Stock\Models\Hold;

/** Why an order was not saved, in words that say what to do. */
final class Refusal
{
    /** @param  int|null  $orderId  the order at hand: what it keeps for itself is free for it */
    public static function text(OrderRefused $e, ?int $orderId = null): string
    {
        $variant = $e->variantId === null ? null : Variant::query()->with(['level', 'product'])->find($e->variantId);

        if ($variant === null) {
            return (string) __("orders.refused.$e->reason", ['number' => $e->number ?? '']);
        }
        $own = $orderId === null ? 0 : (int) Hold::query()->where(['ref_type' => 'order', 'ref_id' => $orderId, 'variant_id' => $variant->id, 'state' => 'held'])->sum('quantity');

        return (string) __('orders.refused.short', [
            'what' => implode(', ', array_filter([$variant->product->name, $variant->label()])), 'free' => ($variant->free() ?? 0) + $own,
        ]);
    }
}
