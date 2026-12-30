<?php

namespace App\Modules\Orders;

use RuntimeException;

final class OrderRefused extends RuntimeException
{
    /** @param 'closed'|'basket'|'changed'|'coupon'|'busy' $reason */
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
