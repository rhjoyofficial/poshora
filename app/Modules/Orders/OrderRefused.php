<?php

namespace App\Modules\Orders;

use RuntimeException;

final class OrderRefused extends RuntimeException
{
    /**
     * @param  'closed'|'basket'|'changed'|'coupon'|'busy'|'old_page'|'step'|'short'|'advance'|'lowered'|'delivery'|'paid'|'payment'  $reason
     * @param  int|null  $variantId  the size that stands in the way
     */
    public function __construct(public readonly string $reason, public readonly ?int $variantId = null)
    {
        parent::__construct($reason);
    }
}
