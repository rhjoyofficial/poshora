<?php

namespace App\Modules\Payouts;

use RuntimeException;

final class PayoutRefused extends RuntimeException
{
    /** @param 'changed'|'closed'|'columns'|'unread'|'empty'|'nothing' $reason */
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
