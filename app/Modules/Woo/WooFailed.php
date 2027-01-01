<?php

namespace App\Modules\Woo;

use RuntimeException;

/** Their shop did not do what we asked. The reason is one of our own words, never their answer. */
final class WooFailed extends RuntimeException
{
    /** @param 'refused'|'silent'|'gone' $why refused = the keys are not taken, gone = there is no WooCommerce at this address */
    public function __construct(public readonly string $why)
    {
        parent::__construct("The WooCommerce shop did not answer as it should: $why");
    }
}
