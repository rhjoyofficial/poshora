<?php

namespace App\Modules\Stock;

use RuntimeException;

/** A count sheet said no. */
final class SheetRefused extends RuntimeException
{
    /** @param 'ended'|'one_open'|'moved'|'empty'|'short'|'unused'|'many'  $reason */
    public function __construct(public readonly string $reason, public readonly ?int $variantId = null)
    {
        parent::__construct("Count sheet refused: $reason");
    }
}
