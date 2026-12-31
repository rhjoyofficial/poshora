<?php

namespace App\Modules\Inbox;

use Illuminate\Support\Carbon;

/** A buyer came back to an old talk through an ad, without a word. */
final readonly class Pressed
{
    /** @param 'messenger' $place */
    public function __construct(public string $place, public string $line, public string $person, public string $ad, public Carbon $at) {}
}
