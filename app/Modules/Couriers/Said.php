<?php

namespace App\Modules\Couriers;

use App\Modules\Couriers\Enums\Phase;

/** What a courier told us about one parcel. */
final class Said
{
    public readonly string $word;

    public function __construct(
        string $word,
        public readonly Phase $phase,
        public readonly ?string $outsideId = null,
        public readonly ?string $code = null,
        public readonly ?int $charge = null,
    ) {
        $this->word = mb_substr($word, 0, 60);
    }
}
