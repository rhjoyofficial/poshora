<?php

namespace App\Modules\Couriers;

use RuntimeException;

/** A courier did not do what was asked. It never carries their text, because that can hold the buyer's data. */
final class CourierFailed extends RuntimeException
{
    /**
     * keys: they do not know these keys
     * refused: they read it and said no; nothing was taken
     * away: they could not be reached at all; nothing was taken
     * busy: too many questions for now; nothing was taken
     * other: the keys are good but belong to another account than our parcels
     * unsure: it was sent and no clear answer came, so it may have been taken
     *
     * @param  'keys'|'refused'|'away'|'busy'|'other'|'unsure'  $why
     * @param  list<string>  $fields  our names of the fields they did not like
     * @param  bool  $barred  turned away without a reason: it may be the keys, or a guard that dislikes one word
     */
    public function __construct(public readonly string $why, public readonly array $fields = [], public readonly bool $barred = false)
    {
        parent::__construct("courier: $why");
    }
}
