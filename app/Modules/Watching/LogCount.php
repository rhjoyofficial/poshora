<?php

namespace App\Modules\Watching;

use App\Support\Counter;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/** Counts the errors that are written into the log, and remembers the last one that was called critical. */
final class LogCount
{
    private const PIECE = 300;

    public static function note(MessageLogged $one): void
    {
        if (! in_array($one->level, ['error', 'critical', 'alert', 'emergency'], true)) {
            return;
        }
        try {
            Counter::hit(self::key(0), self::PIECE * 3);
            // These words are our own. An error of the program can quote somebody, so of those only the number counts.
            $one->level === 'error' || Cache::put('watch:critical', Str::limit(Str::ascii($one->message), 110), self::PIECE * 2);
        } catch (Throwable) {
            // The log works without the counter too, and a fault of the counter must not write into the log again.
        }
    }

    public static function errors(): int
    {
        return Counter::now(self::key(0)) + Counter::now(self::key(1));
    }

    public static function critical(): ?string
    {
        $said = Cache::get('watch:critical');

        return is_string($said) ? $said : null;
    }

    private static function key(int $before): string
    {
        return 'watch:errors:'.(intdiv(now()->getTimestamp(), self::PIECE) - $before);
    }
}
