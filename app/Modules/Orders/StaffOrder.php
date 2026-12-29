<?php

namespace App\Modules\Orders;

/** What the seller filled in for a buyer, already checked. */
final class StaffOrder
{
    /**
     * @param  int|null  $delivery  the charge typed by the seller, or null for the usual one
     * @param  int  $lowered  money off by hand
     * @param  int  $seenTotal  the sum that stood on the page
     */
    public function __construct(
        public readonly Buyer $buyer,
        public readonly Basket $basket,
        public readonly ?int $delivery,
        public readonly int $lowered,
        public readonly int $seenTotal,
    ) {}
}
