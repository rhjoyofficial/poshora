<?php

namespace App\Modules\Design;

use RuntimeException;

/** Something that cannot be done to a design. The reason is a line in lang/design.php. */
final class DesignRefused extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("Design refused: $reason");
    }
}
