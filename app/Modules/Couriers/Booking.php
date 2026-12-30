<?php

namespace App\Modules\Couriers;

/** Everything a courier needs to know about one parcel. */
final class Booking
{
    public function __construct(
        public readonly string $ref,
        public readonly string $name,
        public readonly string $phone,
        public readonly string $address,
        public readonly int $collect,
        public readonly int $weight,
        public readonly int $pieces,
        public readonly int $worth,
        public readonly string $goods,
        public readonly ?string $note,
        public readonly ?string $areaId = null,
        public readonly ?string $areaName = null,
        public readonly ?string $phone2 = null,
    ) {}

    /** Whole taka. Amounts with poisha are stopped before they come here. */
    public function taka(): int
    {
        return intdiv($this->collect, 100);
    }
}
