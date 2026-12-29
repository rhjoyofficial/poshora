<?php

namespace App\Modules\Orders;

use App\Modules\Catalogue\Models\Variant;

final class QuoteLine
{
    /** @param int|null $free pieces that can be sold now, or null for no limit */
    public function __construct(
        public readonly Variant $variant,
        public readonly int $quantity,
        public readonly int $price,
        public readonly ?int $free,
    ) {}

    public function total(): int
    {
        return $this->price * $this->quantity;
    }

    public function short(): bool
    {
        return $this->free !== null && $this->free < $this->quantity;
    }
}
