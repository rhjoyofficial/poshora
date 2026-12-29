<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Counts within a time window. The framework's own counter can start again from
 * one when several requests open the window together, so a limit leaks.
 */
final class Counter
{
    /** Counts this one and gives back the new total. */
    public static function hit(string $key, int $seconds): int
    {
        if (Cache::add($key, 1, $seconds)) {
            Cache::put("$key:ends", now()->getTimestamp() + $seconds, $seconds);

            return 1;
        }

        $count = (int) Cache::increment($key);

        // The window closed between the two lines above, so give the new one an end.
        if ($count === 1) {
            Cache::put($key, 1, $seconds);
        }

        return $count;
    }

    /** How many so far, without adding one. */
    public static function now(string $key): int
    {
        return (int) Cache::get($key);
    }

    public static function secondsLeft(string $key, int $seconds): int
    {
        $ends = Cache::get("$key:ends");

        return max(1, is_numeric($ends) ? (int) $ends - now()->getTimestamp() : $seconds);
    }
}
