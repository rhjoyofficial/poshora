<?php

namespace App\Modules\Profit;

use App\Modules\Ads\Models\AdDay;
use App\Modules\Profit\Models\CostEntry;
use stdClass;

/** Everything the ads cost: what was read or typed for a campaign, and what a person wrote among the costs. Asked for here only, so no page can forget one. */
final class AdCosts
{
    /** @return list<array{day: string, product: int|null, amount: int}> */
    public static function days(Period $in): array
    {
        $typed = CostEntry::query()->toBase()->where('kind', 'ads')->whereBetween('day', [$in->first, $in->last])
            ->groupBy('day', 'product_id')->havingRaw('sum(amount) <> 0')->selectRaw('day, product_id, sum(amount) as amount')->orderBy('day')->get();
        $campaigns = AdDay::query()->toBase()->whereBetween('day', [$in->first, $in->last])->groupBy('day')->selectRaw('day, null as product_id, sum(amount) as amount')->orderBy('day')->get();

        return array_values($typed->concat($campaigns)->map(fn (stdClass $row) => ['day' => (string) $row->day, 'product' => $row->product_id === null ? null : (int) $row->product_id, 'amount' => (int) $row->amount])->all());
    }

    public static function ofCampaigns(Period $in): int
    {
        return (int) AdDay::query()->whereBetween('day', [$in->first, $in->last])->sum('amount');
    }
}
