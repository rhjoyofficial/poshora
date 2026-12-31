<?php

namespace App\Modules\Inbox;

use RuntimeException;

/** An answer that we do not even try to send. */
final class ReplyRefused extends RuntimeException
{
    /** @param 'closed'|'line'|'paid'|'twice' $why */
    public function __construct(public readonly string $why)
    {
        parent::__construct("reply: $why");
    }
}
