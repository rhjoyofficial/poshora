<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/** Whole days as people here mean them: Dhaka time, first and last day included. */
final class Day
{
    private const HERE = 'Asia/Dhaka';

    /** The first moment of a day written as 2026-12-31. Null if there is no such day. */
    public static function start(?string $typed): ?Carbon
    {
        if ($typed === null || preg_match('/^(20\d\d)-(\d\d)-(\d\d)$/D', $typed, $part) !== 1 || ! checkdate((int) $part[2], (int) $part[3], (int) $part[1])) {
            return null;
        }

        return Carbon::create((int) $part[1], (int) $part[2], (int) $part[3], 0, 0, 0, self::HERE)?->utc();
    }

    /** The moment after its last one, so the whole day still counts. */
    public static function end(?string $typed): ?Carbon
    {
        return self::start($typed)?->addDay();
    }

    /** The first moment of this month. */
    public static function monthStart(): Carbon
    {
        return Carbon::now(self::HERE)->startOfMonth()->utc();
    }

    public static function first(?Carbon $start): string
    {
        return $start === null ? '' : $start->copy()->setTimezone(self::HERE)->format('Y-m-d');
    }

    public static function last(?Carbon $end): string
    {
        return $end === null ? '' : $end->copy()->subSecond()->setTimezone(self::HERE)->format('Y-m-d');
    }
}
