<?php

namespace App\Modules\Ads\Contracts;

use App\Modules\Ads\AdFailed;
use App\Modules\Ads\Models\AdAccount;
use App\Modules\Ads\Sale;

interface AdSender
{
    /** @throws AdFailed */
    public function send(AdAccount $account, Sale $sale): void;
}
