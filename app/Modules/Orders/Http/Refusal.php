<?php

namespace App\Modules\Orders\Http;

use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\OrderRefused;

/** Why an order was not saved, in words that say what to do. */
final class Refusal
{
    public static function text(OrderRefused $e): string
    {
        $variant = $e->variantId === null ? null : Variant::query()->with(['level', 'product'])->find($e->variantId);

        return (string) ($variant === null
            ? __("orders.refused.$e->reason")
            : __('orders.refused.short', [
                'what' => implode(', ', array_filter([$variant->product->name, $variant->label()])), 'free' => $variant->free() ?? 0,
            ]));
    }
}
