<?php

namespace App\Support\Sheets;

use RuntimeException;

final class SheetFault extends RuntimeException
{
    /** @param 'kind'|'large' $why */
    public function __construct(public readonly string $why)
    {
        parent::__construct($why);
    }
}
