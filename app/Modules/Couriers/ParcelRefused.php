<?php

namespace App\Modules\Couriers;

use RuntimeException;

/** Something about a parcel cannot be done now. The reason has a text in lang/couriers.php. */
final class ParcelRefused extends RuntimeException
{
    /** @param 'old_page'|'step'|'has_one'|'poisha'|'keys'|'place'|'area'|'moving'|'away'|'code_used'|'is_there'|'early'|'silent'|'counted'|'going_back'|'paying' $reason */
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
