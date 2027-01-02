<?php

namespace App\Modules\Domains\Jobs;

use App\Modules\Domains\Contracts\DomainHost;
use App\Modules\Domains\Models\Domain;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/** Takes a name off the outside service, unless a shop uses it by now. */
final class CloseOutside implements ShouldQueue
{
    use Queueable;

    public int $tries = 6;

    /** @var list<int> */
    public array $backoff = [60, 300, 1800, 7200, 43200];

    public function __construct(public readonly ?string $outsideId, public readonly string $host) {}

    /** Written down first. A queue can lose its work, and six tries can be too few. */
    public static function soon(?string $outsideId, string $host): void
    {
        DB::table('names_to_close')->upsert(['host' => $host, 'outside_id' => $outsideId, 'since' => now()], ['host'], ['outside_id']);
        self::dispatch($outsideId, $host)->afterCommit();
    }

    public function handle(DomainHost $outside): void
    {
        Domain::turn($this->host)->block(10, function () use ($outside): void {
            // No id was saved, but the name may be open all the same: the server
            // can stop between opening it and writing that down.
            $id = $this->outsideId ?? $outside->find($this->host);

            if ($id !== null && ! DB::scalar('select outside_id_is_used(?)', [$id])) {
                $outside->close($id);
            }
            // Closed, never open, or used by a shop again.
            DB::table('names_to_close')->where('host', $this->host)->where(fn ($same) => $same->whereNull('outside_id')->orWhere('outside_id', $id))->delete();
        });
    }
}
