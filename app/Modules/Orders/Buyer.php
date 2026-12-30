<?php

namespace App\Modules\Orders;

/** What the buyer typed, already checked. */
final class Buyer
{
    /** @param 'dhaka'|'outside' $area */
    public function __construct(
        public readonly string $name,
        public readonly string $phone,
        public readonly string $address,
        public readonly string $area,
        public readonly ?string $note = null,
        public readonly ?string $phone2 = null,
    ) {}
}
