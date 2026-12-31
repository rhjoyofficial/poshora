<?php

namespace App\Modules\Payments;

use RuntimeException;

/** The payment company did not do what was asked. It never carries their text. */
final class PayFailed extends RuntimeException
{
    /**
     * keys: they do not know these keys
     * refused: they read it and said no; no money moved
     * away: they could not be reached; no money moved
     * busy: too many questions for now; no money moved
     * unsure: it was sent and no clear answer came, so money may have moved
     *
     * @param  'keys'|'refused'|'away'|'busy'|'unsure'  $why
     * @param  string|null  $number  their number for it
     */
    public function __construct(public readonly string $why, public readonly ?string $number = null)
    {
        parent::__construct("payment: $why ".($number ?? ''));
    }
}
