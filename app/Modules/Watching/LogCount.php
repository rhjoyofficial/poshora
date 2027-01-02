<?php

namespace App\Modules\Watching;

use App\Support\Counter;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/** Counts the errors that are written into the log, and remembers each one that was called critical. */
final class LogCount
{
    private const PIECE = 300;

    /** Different ones within a piece. */
    private const MANY = 20;

    public static function note(MessageLogged $one): void
    {
        if (! in_array($one->level, ['error', 'critical', 'alert', 'emergency'], true)) {
            return;
        }
        try {
            Counter::hit(self::key(0), self::PIECE * 3);
            // These words are our own. An error of the program can quote somebody, so of those only the number counts.
            $one->level === 'error' || self::keep(Str::limit(Str::ascii($one->message), 110));
        } catch (Throwable) {
            // The log works without the counter too, and a fault of the counter must not write into the log again.
        }
    }

    public static function errors(): int
    {
        return Counter::now(self::key(0)) + Counter::now(self::key(1));
    }

    /** @return array<string, string> a short sign => what was said. Each is a fault of its own, so that none hides another. */
    public static function critical(): array
    {
        $said = [];
        foreach ([0, 1] as $before) {
            for ($i = 1; $i <= min(self::MANY, Counter::now(self::slot($before))); $i++) {
                $one = Cache::get(self::slot($before).":$i");
                is_string($one) && $said[self::sign($one)] = $one;
            }
        }

        return $said;
    }

    private static function keep(string $said): void
    {
        $slot = self::slot(0);
        if (Cache::add("$slot:".self::sign($said), 1, self::PIECE * 3) && ($place = Counter::hit($slot, self::PIECE * 3)) <= self::MANY) {
            Cache::put("$slot:$place", $said, self::PIECE * 3);
        }
    }

    private static function sign(string $said): string
    {
        return substr(hash('sha256', $said), 0, 12);
    }

    private static function slot(int $before): string
    {
        return 'watch:critical:'.(intdiv(now()->getTimestamp(), self::PIECE) - $before);
    }

    private static function key(int $before): string
    {
        return 'watch:errors:'.(intdiv(now()->getTimestamp(), self::PIECE) - $before);
    }
}
