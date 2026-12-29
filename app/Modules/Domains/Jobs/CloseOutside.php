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

    public function __construct(public readonly string $outsideId, public readonly string $host) {}

    public function handle(DomainHost $outside): void
    {
        Domain::turn($this->host)->block(10, function () use ($outside): void {
            if (! DB::scalar('select outside_id_is_used(?)', [$this->outsideId])) {
                $outside->close($this->outsideId);
            }
        });
    }
}
