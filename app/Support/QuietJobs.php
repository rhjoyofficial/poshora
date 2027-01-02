<?php

namespace App\Support;

use Laravel\Horizon\JobPayload;
use Laravel\Horizon\Repositories\RedisJobRepository;
use RuntimeException;

/** What Horizon remembers of a broken job. Like our own list: where it broke, and not the row or the letter it was about. */
final class QuietJobs extends RedisJobRepository
{
    /**
     * @param  \Throwable  $exception
     * @param  string  $connection
     * @param  string  $queue
     */
    public function failed($exception, $connection, $queue, JobPayload $payload): void
    {
        parent::failed(new RuntimeException(DatabaseFault::told($exception)), $connection, $queue, $payload);
    }
}
