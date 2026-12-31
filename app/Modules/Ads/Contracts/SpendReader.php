<?php

namespace App\Modules\Ads\Contracts;

use App\Modules\Ads\AdFailed;
use App\Modules\Ads\Models\SpendAccount;

interface SpendReader
{
    /**
     * @param  string  $from  the first day, as 2026-12-31
     * @return list<array{id: string, name: string, day: string, spend: string, currency: string}>
     *
     * @throws AdFailed
     */
    public function read(SpendAccount $account, string $from, string $to): array;

    /**
     * The campaign that an ad belongs to. Null if it is not an ad of this account.
     *
     * @return array{id: string, name: string}|null
     *
     * @throws AdFailed
     */
    public function campaignOf(SpendAccount $account, string $ad): ?array;
}
