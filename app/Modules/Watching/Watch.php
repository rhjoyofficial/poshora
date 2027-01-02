<?php

namespace App\Modules\Watching;

use App\Support\Counter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/** One round of the watch. What is new is told at once, what goes on is told again now and then. */
final class Watch
{
    /** Hours until the same fault is told again. */
    private const AGAIN_URGENT = 6;

    private const AGAIN = 24;

    /** Minutes until the next try when nobody could be reached. */
    private const UNREACHED = 10;

    /** So often in a day one fault is told, also if it comes and goes. So none uses up the alarms of the others. */
    private const TIMES = 6;

    /** And so often all that came from the log as critical, together. */
    private const TIMES_CRITICAL = 20;

    /** Minutes without the fault until it counts as over. One that comes and goes is one fault. */
    private const QUIET = 10;

    public function __construct(private readonly Look $look, private readonly Alarm $alarm) {}

    public static function isOn(): bool
    {
        return (bool) config('poshora.watch.on');
    }

    public function round(): void
    {
        Beats::send();
        foreach ($this->look->all() as $fault) {
            DB::table('watch_faults')->upsert(['name' => $fault->name, 'text' => $fault->text, 'urgent' => $fault->urgent, 'began_at' => now(), 'seen_at' => now()], ['name'], ['text', 'urgent', 'seen_at']);
        }
        $this->tell();
        $this->over();

        // A watcher outside waits for this. When it does not come, the whole server is down.
        $address = (string) config('poshora.watch.beat');
        try {
            $address === '' || Http::timeout(5)->get($address);
        } catch (Throwable) {
            // The next one is due in a minute.
        }
    }

    private function tell(): void
    {
        $hour = (int) now()->timezone('Asia/Dhaka')->format('G');
        $due = DB::table('watch_faults')->where('seen_at', '>=', now()->subMinutes(self::QUIET))
            ->when($hour < 9 || $hour >= 22, fn ($query) => $query->where('urgent', true))
            ->where(fn ($due) => $due->whereNull('told_at')
                ->orWhere(fn ($one) => $one->where('reached', false)->where('told_at', '<=', now()->subMinutes(self::UNREACHED)))
                ->orWhere(fn ($one) => $one->where('urgent', true)->where('told_at', '<=', now()->subHours(self::AGAIN_URGENT)))
                ->orWhere('told_at', '<=', now()->subHours(self::AGAIN)));
        // Taken before it is told, so that two rounds at one moment do not both tell it.
        $rows = DB::transaction(function () use ($due) {
            $rows = $due->orderByDesc('urgent')->orderBy('began_at')->lock('for update skip locked')->get()->filter(fn ($row) => self::hasShare($row->name));
            DB::table('watch_faults')->whereIn('name', $rows->pluck('name'))->update(['told_at' => now(), 'reached' => false]);

            return $rows;
        });
        if ($rows->isEmpty()) {
            return;
        }
        if ($this->alarm->send($rows->pluck('text')->implode('. ').'.')) {
            DB::table('watch_faults')->whereIn('name', $rows->pluck('name'))->update(['reached' => true]);
            $rows->each(fn ($row) => Counter::hit(self::share($row->name), 86400));
        }
    }

    private static function hasShare(string $name): bool
    {
        return Counter::now(self::share($name)) < (str_starts_with($name, Look::CRITICAL) ? self::TIMES_CRITICAL : self::TIMES);
    }

    private static function share(string $name): string
    {
        return 'watch:told:'.(str_starts_with($name, Look::CRITICAL) ? Look::CRITICAL : $name);
    }

    private function over(): void
    {
        $rows = DB::table('watch_faults')->where('seen_at', '<', now()->subMinutes(self::QUIET))->get();
        DB::table('watch_faults')->whereIn('name', $rows->pluck('name'))->delete();
        $good = $rows->filter(fn ($row) => $row->urgent && $row->reached && ! in_array($row->name, Look::ONCE, true) && ! str_starts_with($row->name, Look::CRITICAL));
        $good->isEmpty() || $this->alarm->send('Good again: '.$good->pluck('name')->implode(', ').'.');
    }
}
