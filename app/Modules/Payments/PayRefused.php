<?php

namespace App\Modules\Payments;

use RuntimeException;

/** We do not begin: nothing was asked of the payment company. */
final class PayRefused extends RuntimeException
{
    /**
     * @param  'off'|'closed'|'amount'|'parcel'|'open'|'many'|'away'|'late'|'soon'|'more'|'changed'|'used'|'decided'|'much'  $why
     */
    public function __construct(public readonly string $why)
    {
        parent::__construct($why);
    }
}
