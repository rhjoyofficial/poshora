<?php

namespace App\Modules\Orders;

use RuntimeException;

final class OrderRefused extends RuntimeException
{
    /**
     * @param  'closed'|'basket'|'changed'|'coupon'|'busy'|'old_page'|'step'|'short'|'advance'|'lowered'|'delivery'|'paid'|'payment'|'twice'  $reason
     * @param  int|null  $variantId  the size that stands in the way
     * @param  int|null  $number  the order that was already made from this page
     */
    public function __construct(public readonly string $reason, public readonly ?int $variantId = null, public readonly ?int $number = null)
    {
        parent::__construct($reason);
    }
}
