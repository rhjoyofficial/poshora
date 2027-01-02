<?php

namespace App\Modules\Watching\Jobs;

use App\Modules\Watching\Beats;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Says that its queue moves. */
final class Beat implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $name) {}

    public function handle(): void
    {
        Beats::came($this->name);
    }
}
