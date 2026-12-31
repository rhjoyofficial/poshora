<?php

namespace App\Modules\Ads\Actions;

use App\Modules\Ads\AdFailed;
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
        [$from, $to] = [$today->copy()->subDays($days)->format('Y-m-d'), $today->format('Y-m-d')];
        $rows = $this->reader->read($account, $from, $to);
        if (array_diff(array_column($rows, 'currency'), ['BDT', 'USD']) !== []) {
            // The rate on the page is that of a dollar.
            throw new AdFailed('money');
        }

        DB::transaction(function () use ($rows, $account, $from, $to): void {
            $campaigns = [];
            foreach ($rows as $row) {
                $campaigns[$row['id']] ??= Campaign::known($account->place, $row['id'], $row['name'], true)?->id;
            }
            // What somebody typed for these days is replaced by what the ad account says, not added to it.
            AdDay::query()->whereIn('campaign_id', array_filter($campaigns))->where('how', 'typed')->whereBetween('day', [$from, $to])->delete();
            foreach ($rows as $row) {
                if ($campaigns[$row['id']] !== null) {
                    $this->put($campaigns[$row['id']], $row['day'], $row['spend'], $row['currency'], $row['currency'] === 'BDT' ? '1' : $account->rate, 'read');
                }
            }
        });
    }

    /**
     * @param  int  $amount  poisha for all these days together
     * @return int|null what stood there before, in poisha; null when the ad account tells these days by itself
     */
    public function type(Campaign $campaign, string $from, string $to, int $amount): ?int
    {
        return DB::transaction(function () use ($campaign, $from, $to, $amount): ?int {
            $mine = AdDay::query()->where('campaign_id', $campaign->id)->whereBetween('day', [$from, $to]);
            $told = AdDay::query()->where('campaign_id', $campaign->id)->where('how', 'read')->exists() ? SpendAccount::query()->where('place', $campaign->place)->first()?->tells() : null;
            if ($told !== null && $to >= $told[0] && $from <= $told[1]) {
                return null;
            }
            $before = (int) $mine->clone()->sum('amount');
            $mine->delete();
            $days = [];
            for ($day = Carbon::parse($from); $day->format('Y-m-d') <= $to; $day->addDay()) {
                $days[$day->format('Y-m-d')] = 1;
            }
            foreach ($amount === 0 ? [] : Shares::of($amount, $days) as $day => $part) {
                $this->put($campaign->id, $day, bcdiv((string) $part, '100', 2), 'BDT', '1', 'typed', History::person());
            }

            return $before;
        });
    }

    /** The owner looked at the bill of the card again: the dollars of the last days were dearer or cheaper than said. */
    public function rate(string $place, string $rate): void
    {
        AdDay::query()->where('how', 'read')->where('currency', 'USD')->where('day', '>=', now('Asia/Dhaka')->subDays(self::FIRST_DAYS)->format('Y-m-d'))
            ->whereIn('campaign_id', Campaign::query()->where('place', $place)->select('id'))->toBase()->update(['rate' => $rate]);
    }

    private function put(int $campaign, string $day, string $spend, string $currency, string $rate, string $how, ?string $by = null): void
    {
        AdDay::query()->toBase()->upsert(
            ['shop_id' => $this->tenant->requireShopId(), 'campaign_id' => $campaign, 'day' => $day, 'spend' => $spend, 'currency' => $currency, 'rate' => $rate, 'amount' => 0, 'how' => $how, 'by_name' => $by],
            ['campaign_id', 'day'],
            // The ad account corrects a day for a while, but what a dollar cost on that day stays.
            ['spend', 'currency', 'how', 'by_name', 'rate' => DB::raw("case when ad_days.how = 'read' and excluded.how = 'read' and ad_days.currency = excluded.currency then ad_days.rate else excluded.rate end")],
        );
    }
}
