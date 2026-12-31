<?php

namespace App\Modules\Stock;

use RuntimeException;

/** The stock book said no. "short" = not enough, "changed" = the number moved while counting, "unused" = the size is out of use. */
final class StockRefused extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly int $variantId)
    {
        parent::__construct("Stock refused: $reason, variant $variantId");
    }
}
