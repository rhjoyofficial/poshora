<?php

namespace App\Modules\Calls;

use RuntimeException;

/** The telephone company said no, or nothing that is sure. */
final class CallFailed extends RuntimeException
{
    public function __construct(public readonly bool $sure, string $detail = '')
    {
        parent::__construct('The telephone company: '.($sure ? 'no ' : 'no sure answer ').$detail);
    }
}
