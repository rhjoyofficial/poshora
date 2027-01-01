<?php

namespace App\Modules\AdMaking\Outside;

use App\Modules\AdMaking\AdMaker;
use App\Modules\AdMaking\Models\MakerAccount;
use App\Modules\Ads\AdFailed;

/** Ads are not made here. */
final class NoMaker implements AdMaker
{
    public function look(string $code, #[\SensitiveParameter] string $key): array
    {
        throw new AdFailed('away');
    }

    public function make(MakerAccount $account, string $part, array $body, string $onceKey): string
    {
        throw new AdFailed('away');
    }

    public function picture(MakerAccount $account, string $jpeg): string
    {
        throw new AdFailed('away');
    }

    public function on(MakerAccount $account, array $numbers): array
    {
        throw new AdFailed('away');
    }

    public function money(MakerAccount $account, string $set): array
    {
        throw new AdFailed('away');
    }

    public function switchOff(MakerAccount $account, string $number): void
    {
        throw new AdFailed('away');
    }
}
