<?php

namespace App\Modules\Ads\Outside;

use App\Modules\Ads\AdFailed;
use App\Modules\Ads\Contracts\SpendReader;
use App\Modules\Ads\Models\SpendAccount;
use Illuminate\Support\Carbon;

/** A stand-in for local work. An account that ends with 9 has a wrong key. */
final class PracticeSpend implements SpendReader
{
    public function read(SpendAccount $account, string $from, string $to): array
    {
        if (str_ends_with($account->code, '9')) {
            throw new AdFailed('keys');
        }
        $rows = [];
        for ($day = Carbon::parse($from); $day->format('Y-m-d') <= $to; $day->addDay()) {
            foreach (['120210000000001' => 'Eid sarees', '120210000000002' => 'Winter shawls'] as $id => $name) {
                $rows[] = ['id' => (string) $id, 'name' => $name, 'day' => $day->format('Y-m-d'), 'spend' => sprintf('%d.%02d', 2 + $day->day % 4, 25), 'currency' => 'USD'];
            }
        }

        return $rows;
    }

    public function campaignOf(SpendAccount $account, string $ad): ?array
    {
        return str_ends_with($ad, '9') ? null : ['id' => '120210000000001', 'name' => 'Eid sarees'];
    }
}
