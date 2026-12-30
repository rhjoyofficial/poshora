<?php

namespace App\Modules\Buying;

use RuntimeException;

final class BuyingRefused extends RuntimeException
{
    /**
     * @param  'short'|'undone'|'part'|'changed'|'pieces'|'paid'|'twice'|'early'  $reason
     * @param  int|null  $variantId  the size that stands in the way
     */
    public function __construct(public readonly string $reason, public readonly ?int $variantId = null)
    {
        parent::__construct($reason);
    }
}
