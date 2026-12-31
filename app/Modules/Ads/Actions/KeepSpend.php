<?php

namespace App\Modules\Ads\Actions;

use App\Modules\Ads\Contracts\SpendReader;
use App\Modules\Ads\Models\AdDay;
use App\Modules\Ads\Models\Campaign;
use App\Modules\Ads\Models\SpendAccount;
use App\Modules\Orders\Actions\History;
use App\Support\Shares;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Writes down what ads cost: read from the ad account, or typed by a person. One line for a campaign and a day. */
final class KeepSpend
{
    /** The ad account still corrects a day for a while. */
    public const LOOK_BACK = 3;

    /** The first time, so that the page is not empty. */
    private const FIRST_DAYS = 31;

    public function __construct(private readonly Tenant $tenant, private readonly SpendReader $reader) {}

    public function read(SpendAccount $account): void
    {
        $today = now('Asia/Dhaka');
        $last = $account->read_at?->copy()->setTimezone('Asia/Dhaka')->startOfDay();
        $days = $last === null ? self::FIRST_DAYS : min(90, self::LOOK_BACK + (int) $last->diffInDays($today->copy()->startOfDay()));
        $rows = $this->reader->read($account, $today->copy()->subDays($days)->format('Y-m-d'), $today->format('Y-m-d'));

        DB::transaction(function () use ($rows, $account): void {
            $campaigns = [];
            foreach ($rows as $row) {
                $campaigns[$row['id']] ??= Campaign::known($account->place, $row['id'], $row['name'], true)?->id;
                if ($campaigns[$row['id']] !== null) {
                    // A day that somebody typed is replaced by what the ad account says, not added to it.
                    $this->put($campaigns[$row['id']], $row['day'], $row['spend'], $row['currency'], $row['currency'] === 'BDT' ? '1' : $account->rate, 'read');
                }
            }
        });
    }

    /**
     * @param  int  $amount  poisha for all these days together
     * @return bool false when the ad account tells these days by itself
     */
    public function type(Campaign $campaign, string $from, string $to, int $amount): bool
    {
        return DB::transaction(function () use ($campaign, $from, $to, $amount): bool {
            $mine = AdDay::query()->where('campaign_id', $campaign->id)->whereBetween('day', [$from, $to]);
            if ($mine->clone()->where('how', 'read')->exists()) {
                return false;
            }
            $mine->delete();
            $days = [];
            for ($day = Carbon::parse($from); $day->format('Y-m-d') <= $to; $day->addDay()) {
                $days[$day->format('Y-m-d')] = 1;
            }
            foreach ($amount === 0 ? [] : Shares::of($amount, $days) as $day => $part) {
                $this->put($campaign->id, $day, bcdiv((string) $part, '100', 2), 'BDT', '1', 'typed', History::person());
            }

            return true;
        });
    }

    private function put(int $campaign, string $day, string $spend, string $currency, string $rate, string $how, ?string $by = null): void
    {
        AdDay::query()->toBase()->upsert(
            ['shop_id' => $this->tenant->requireShopId(), 'campaign_id' => $campaign, 'day' => $day, 'spend' => $spend, 'currency' => $currency, 'rate' => $rate, 'amount' => 0, 'how' => $how, 'by_name' => $by],
            ['campaign_id', 'day'], ['spend', 'currency', 'rate', 'how', 'by_name'],
        );
    }
}
