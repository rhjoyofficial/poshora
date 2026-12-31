<?php

namespace App\Modules\Ads;

use RuntimeException;

/** An ad account did not take an order. It never carries their text, because that can repeat what we sent. */
final class AdFailed extends RuntimeException
{
    /**
     * keys: the number or the key is not theirs, or may not do this
     * refused: they read it and said no
     * money: the account counts in a money whose rate nobody told us
     * away: not reached, or too busy; worth another try
     *
     * @param  'keys'|'refused'|'money'|'away'  $why
     */
    public function __construct(public readonly string $why)
    {
        parent::__construct("ads: $why");
    }
}
