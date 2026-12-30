<?php

namespace App\Modules\Returns;

use RuntimeException;

final class ReturnRefused extends RuntimeException
{
    /** @param  'step'|'done'|'pieces'|'short'|'photo'|'answered'  $reason */
    public function __construct(public readonly string $reason, public readonly ?int $variantId = null)
    {
        parent::__construct($reason);
    }
}
