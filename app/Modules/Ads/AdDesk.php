<?php

namespace App\Modules\Ads;

use App\Modules\Ads\Contracts\AdSender;
use App\Modules\Ads\Enums\AdPlace;
use App\Modules\Ads\Outside\MetaSender;
use App\Modules\Ads\Outside\PracticeSender;
use App\Modules\Ads\Outside\TiktokSender;
use LogicException;

/** Knows who speaks to which ad account. */
final class AdDesk
{
    public function __construct(private readonly bool $practice = false) {}

    public function for(AdPlace $place): AdSender
    {
        return match (true) {
            ! $place->takesKey() => throw new LogicException('Nothing is sent there by the server.'),
            $this->practice => new PracticeSender,
            $place === AdPlace::Meta => new MetaSender,
            default => new TiktokSender,
        };
    }
}
