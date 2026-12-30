<?php

namespace App\Modules\Import;

/** One size or colour of a product somebody has elsewhere. */
final readonly class Kind
{
    /**
     * @param  int|null  $price  poisha
     * @param  'in'|'out'|'unknown'  $stock
     * @param  int|null  $pieces  only if the other side said a number
     */
    public function __construct(
        public string $option1 = '',
        public string $option2 = '',
        public ?string $code = null,
        public ?int $price = null,
        public ?int $offer = null,
        public string $stock = 'unknown',
        public ?int $pieces = null,
    ) {}
}
