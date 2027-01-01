<?php

namespace App\Modules\Design;

use App\Modules\AdMaking\Making;
use App\Modules\AdMaking\Models\MadeAd;
use App\Modules\Catalogue\Models\Product;

/** An ad as somebody asked for it in the chat. It becomes a draft; the seller looks at it on its own page and presses there. */
final class Adverts
{
    /**
     * @param  array<string, mixed>  $step  its text was made clean already
     * @return array{product_id: int, text: string|null, day_amount: int|null, days: int|null}
     *
     * @throws DesignRefused
     */
    public static function plan(array $step, Amounts $said): array
    {
        $ids = is_array($step['products'] ?? null) ? array_values(array_filter($step['products'], is_int(...))) : [];
        count($ids) === 1 || throw new DesignRefused('ad_product');
        $product = Product::query()->where('status', 'live')->find($ids[0]) ?? throw new DesignRefused('ad_product');
        MadeAd::query()->where('state', 'draft')->count() < Making::DRAFTS || throw new DesignRefused('ad_many');
        // Money only as the seller typed it. What was not said is asked on the page.
        $day = isset($step['amount']) ? $said->take($step['amount']) : null;
        $days = isset($step['days']) ? $said->take($step['days']) : null;
        if (($day !== null && ($day < Making::LEAST || $day > Making::MOST || $day % 100 !== 0)) || ($days !== null && ($days % 100 !== 0 || $days < 100 || $days > Making::DAYS * 100))) {
            throw new DesignRefused('ad_bounds');
        }
        $text = is_string($step['text'] ?? null) ? mb_substr($step['text'], 0, Making::TEXT) : '';

        return ['product_id' => $product->id, 'text' => $text === '' ? null : $text, 'day_amount' => $day, 'days' => $days === null ? null : intdiv($days, 100)];
    }
}
