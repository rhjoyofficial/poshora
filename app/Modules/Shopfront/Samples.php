<?php

namespace App\Modules\Shopfront;

/**
 * Things to look at while a new shop is still empty. They exist only on the
 * preview page: nothing is saved, so they can never reach buyers or a total.
 */
final class Samples
{
    /** @return list<Card> */
    public static function cards(): array
    {
        return array_map(fn (array $one) => new Card(
            null, __("shopfront.sample.$one[0]"), '', $one[1], false, null, false,
            Picture::file("/samples/$one[0].webp", $one[2], $one[3]),
        ), [['sari', 185000, 640, 800], ['panjabi', 235000, 640, 800], ['kantha', 370000, 800, 640]]);
    }
}
