<?php

namespace App\Support;

/** Money is whole poisha in an integer, everywhere. This is the only door in and out. */
final class Money
{
    /** 100 crore taka: far above any price, far below what the column can hold. */
    public const MOST = 100_000_000_000;

    /** "1,78,559" or "1,850.50", the way people write taka here. */
    public static function show(int $poisha): string
    {
        $taka = (string) intdiv(abs($poisha), 100);
        $rest = abs($poisha) % 100;
        $head = substr($taka, 0, -3);
        $text = ($head === '' ? '' : preg_replace('/\B(?=(\d{2})+$)/', ',', $head).',').substr($taka, -3);

        return ($poisha < 0 ? '-' : '').$text.($rest === 0 ? '' : '.'.str_pad((string) $rest, 2, '0', STR_PAD_LEFT));
    }

    /** "3700.50", as a form would send it. */
    public static function plain(int $poisha): string
    {
        return intdiv($poisha, 100).'.'.str_pad((string) ($poisha % 100), 2, '0', STR_PAD_LEFT);
    }

    /** Reads "3,700", "৩৭০০" or "3700.50". Null if it is not a clear amount, as "12,50" from another country. */
    public static function read(string|int|null $typed): ?int
    {
        $text = str_replace([' ', "\u{09F3}"], '', Phone::latinDigits((string) $typed));
        // A comma stands before three digits, or before two when three follow at the end.
        if (preg_match('/^\d{1,3}(?:,\d{2,3})*,\d{3}(?:\.|$)/D', $text) === 1) {
            $text = str_replace(',', '', $text);
        }

        if (preg_match('/^(\d{1,9})(?:\.(\d{1,2}))?$/D', $text, $found) !== 1) {
            return null;
        }

        $poisha = (int) $found[1] * 100 + (int) str_pad($found[2] ?? '', 2, '0');

        return $poisha > self::MOST ? null : $poisha;
    }
}
