<?php

namespace App\Modules\Domains\Jobs;

use App\Modules\Domains\Contracts\DomainHost;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class CloseOutside implements ShouldQueue
{
    use Queueable;

    public int $tries = 6;

    /** @var list<int> */
    public array $backoff = [60, 300, 1800, 7200, 43200];

    public function __construct(public readonly string $outsideId) {}

    public function handle(DomainHost $outside): void
    {
        $outside->close($this->outsideId);
    }
}
