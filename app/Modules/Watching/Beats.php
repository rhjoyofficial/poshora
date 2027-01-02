<?php

namespace App\Modules\Watching;

use App\Modules\Watching\Jobs\Beat;
use Illuminate\Support\Facades\Cache;

/**
 * Each queue gets a small job every minute, and it writes down when it was done. So a worker that runs
 * and does nothing is seen as well as one that is not there.
 */
final class Beats
{
    /** Minutes until a queue counts as standing still. One import may take a quarter of an hour. */
    private const QUEUES = ['default' => 4, 'couriers' => 4, 'messages' => 4, 'wishes' => 4, 'imports' => 25];

    private const CLOCK = 3;

    private const KEEP = 30 * 86400;

    /** Called by the clock. */
    public static function send(): void
    {
        self::came('clock');
        foreach (array_keys(self::QUEUES) as $queue) {
            // A new server has time until its workers run.
            Cache::add("watch:beat:$queue", now()->getTimestamp(), self::KEEP);
            // The last one still waits, so another one would only make the row longer.
            if (Cache::add("watch:sent:$queue", 1, 600)) {
                Beat::dispatch($queue)->onConnection($queue === 'imports' && config('queue.default') !== 'sync' ? 'slow' : null)->onQueue($queue);
            }
        }
    }

    public static function came(string $name): void
    {
        Cache::put("watch:beat:$name", now()->getTimestamp(), self::KEEP);
        Cache::forget("watch:sent:$name");
    }

    /** @return array<string, int> the queues that stand still, with the minutes */
    public static function late(): array
    {
        return array_filter(array_map(self::age(...), array_combine($names = array_keys(self::QUEUES), $names)), fn (int $age, string $queue) => $age >= self::QUEUES[$queue], ARRAY_FILTER_USE_BOTH);
    }

    /** For a watcher outside: the clock goes and all queues move. */
    public static function works(): bool
    {
        return Cache::get('watch:beat:clock') !== null && self::age('clock') < self::CLOCK && self::late() === [];
    }

    private static function age(string $name): int
    {
        $at = Cache::get("watch:beat:$name");

        return is_numeric($at) ? intdiv(now()->getTimestamp() - (int) $at, 60) : 0;
    }
}
