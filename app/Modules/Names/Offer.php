<?php

namespace App\Modules\Names;

/** What a name costs us with the seller, in US cents for a year. */
final readonly class Offer
{
    public function __construct(public int $first, public int $later) {}
}
