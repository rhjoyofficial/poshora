<?php

namespace App\Support;

/** Money is whole poisha in an integer, everywhere. This is the only door in and out. */
final class Money
{
    /** 100 crore taka: far above any price, far below what the column can hold. */
    public const MOST = 100_000_000_000;

    /** Reads "3,700", "৩৭০০" or "3700.50". Null if it is not a clear amount. */
    public static function read(string|int|null $typed): ?int
    {
        $text = str_replace([',', ' ', "\u{09F3}"], '', Phone::latinDigits((string) $typed));

        if (preg_match('/^(\d{1,9})(?:\.(\d{1,2}))?$/D', $text, $found) !== 1) {
            return null;
        }

        $poisha = (int) $found[1] * 100 + (int) str_pad($found[2] ?? '', 2, '0');

        return $poisha > self::MOST ? null : $poisha;
    }
}
