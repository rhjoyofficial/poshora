<?php

namespace App\Modules\Calls;

use RuntimeException;

final class CallRefused extends RuntimeException
{
    /** @param 'line'|'self'|'busy'|'money'|'often'|'buyer'|'day'|'company' $reason */
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
