<?php

namespace App\Modules\Ads\Outside;

use App\Modules\Ads\AdFailed;
use App\Modules\Ads\Contracts\AdSender;
use App\Modules\Ads\Models\AdAccount;
use App\Modules\Ads\Sale;

/** For work on this computer: nothing leaves it. A key with "wrong" in it is refused. */
final class PracticeSender implements AdSender
{
    public function send(AdAccount $account, Sale $sale): void
    {
        if (str_contains((string) $account->secret, 'wrong')) {
            throw new AdFailed('keys');
        }
    }
}
