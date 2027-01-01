<?php

namespace App\Modules\Writing;

use RuntimeException;

final class WriterFailed extends RuntimeException
{
    /** @param  'off'|'away'|'busy'|'odd'|'refused'  $why */
    public function __construct(public readonly string $why, public readonly int $read = 0, public readonly int $wrote = 0)
    {
        parent::__construct("The writer failed: $why");
    }
}
