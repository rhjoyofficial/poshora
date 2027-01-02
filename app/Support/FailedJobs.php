<?php

namespace App\Support;

use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
use RuntimeException;

/** The list of broken jobs. The usual one keeps the whole error, and with it the row or the letter it was about. */
final class FailedJobs extends DatabaseUuidFailedJobProvider
{
    /**
     * @param  string  $connection
     * @param  string  $queue
     * @param  string  $payload
     * @param  \Throwable  $exception
     */
    public function log($connection, $queue, $payload, $exception): ?string
    {
        return parent::log($connection, $queue, $payload, new RuntimeException(DatabaseFault::told($exception)));
    }
}
