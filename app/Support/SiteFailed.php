<?php

namespace App\Support;

use RuntimeException;

/** A stranger's site was not read. The reason is one of our own words, never their answer. */
final class SiteFailed extends RuntimeException
{
    /** @param 'address'|'unknown'|'silent'|'jumps'|'unwelcome'|'time' $why */
    public function __construct(public readonly string $why)
    {
        parent::__construct("The site was not read: $why");
    }
}
