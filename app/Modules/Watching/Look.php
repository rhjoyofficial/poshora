<?php

namespace App\Modules\Watching;

use App\Support\Counter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

/** Looks at everything that can stand still or wait for a person. */
final class Look
{
    /** These happen and are over. Nobody has to hear that they are over. */
    public const ONCE = ['errors', 'jobs', 'codes'];

    public const CRITICAL = 'critical.';

    /** @return list<Fault> */
    public function all(): array
    {
        $found = [];
        foreach (Beats::late() as $queue => $minutes) {
            $found[] = new Fault("queue.$queue", "The queue $queue stands still since $minutes minutes");
        }
        foreach (Outside::down() as $who) {
            $found[] = new Fault("outside.$who", Outside::WHO[$who].' does not work just now');
        }
        array_push($found, ...Backups::late());
        foreach (LogCount::critical() as $sign => $said) {
            $found[] = new Fault(self::CRITICAL.$sign, $said);
        }
        if (($errors = LogCount::errors()) >= (int) config('poshora.watch.errors')) {
            $found[] = new Fault('errors', "$errors errors in the last minutes, see the log");
        }
        if (($wrong = Counter::now('watch:wrong-codes')) >= (int) config('poshora.watch.wrong_codes')) {
            $found[] = new Fault('codes', "$wrong wrong sign-in codes within an hour");
        }
        if (($full = $this->full()) >= (int) config('poshora.watch.disk')) {
            $found[] = new Fault('disk', "The disk is $full % full");
        }
        if (($most = (int) config('poshora.watch.memory')) > 0 && ($full = $this->memory()) >= $most) {
            $found[] = new Fault('memory', "The memory for sign-ins and queues is $full % full");
        }
        $jobs = DB::table((string) config('queue.failed.table'))->where('failed_at', '>', now()->subHour())->count();
        if ($jobs > 0) {
            $found[] = new Fault('jobs', "$jobs jobs broke within an hour (queue:failed)", $jobs >= 20);
        }

        $shops = DB::select('select shop_id from reported_shops()');
        if ($shops !== []) {
            $found[] = new Fault('reports', count($shops).' shops invite people who do not know them, number '.implode(', ', array_slice(array_column($shops, 'shop_id'), 0, 5)), false);
        }
        $names = DB::table('names_to_close')->where('since', '<', now()->subDays(3))->count();
        if ($names > 0) {
            $found[] = new Fault('names', "$names names could not be closed outside for days (names_to_close)", false);
        }

        return [...$found, ...$this->waiting()];
    }

    /** @return list<Fault> */
    private function waiting(): array
    {
        $row = DB::selectOne('select * from waits_for_us()');
        $texts = ['bills' => 'payments of plans that nobody could settle (bills:look)', 'names' => 'names paid and not there (names:look)', 'calls' => 'calls without an end since yesterday (calls:look)'];

        return array_values(array_filter(array_map(fn (string $what, string $text) => $row->$what > 0 ? new Fault("waits.$what", $row->$what." $text", false) : null, array_keys($texts), $texts)));
    }

    /** When it is full, people are signed out and no new work is taken in. */
    private function memory(): int
    {
        $about = Redis::info('memory');
        $most = (int) ($about['maxmemory'] ?? 0);

        return $most === 0 ? 0 : (int) round(100 * (int) ($about['used_memory'] ?? 0) / $most);
    }

    private function full(): int
    {
        [$all, $free] = [disk_total_space(storage_path()), disk_free_space(storage_path())];

        return $all === false || $free === false || $all <= 0.0 ? 0 : (int) round(100 * (1 - $free / $all));
    }
}
