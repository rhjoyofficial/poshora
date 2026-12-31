<?php

namespace App\Modules\Profit;

use App\Modules\Ads\Models\AdDay;
use App\Modules\Ads\Models\Campaign;
use App\Modules\Orders\Models\Order;
use App\Modules\Profit\Models\CostEntry;

/**
 * What each campaign brought and what it cost. The orders of all campaigns and those without a sign are together
 * the orders of the month, so nothing is spread or guessed.
 */
final class ByCampaign
{
    private const NOTHING = ['ads' => 0, 'placed' => 0, 'way' => 0, 'delivered' => 0, 'back' => 0, 'sales' => 0, 'goods' => 0, 'courier' => 0, 'waits' => 0];

    public function __construct(private readonly Facts $facts) {}

    /**
     * @return array{rows: list<array{id: int|null, name: string|null, place: string|null, ads: int, placed: int, way: int, delivered: int, back: int, sales: int, goods: int, courier: int, waits: int, left: int, each: int|null}>, other_ads: int}
     *                                                                                                                                                                                                                                                id null: orders without a sign; waits: orders whose cost or charge is not known; each: ads for one delivered order
     */
    public function of(Period $in): array
    {
        $rows = [];
        // The same sums as in the month.
        foreach ($this->facts->orders($in, <<<'SQL'
            select campaign_id, count(*) filter (where counts and sold) as delivered, count(*) filter (where counts and (back or refused)) as back,
                   coalesce(sum(total) filter (where counts and sold), 0) - coalesce(sum(total) filter (where counts and back), 0) + coalesce(sum(paid) filter (where counts and refused), 0) as sales,
                   coalesce(sum(cost) filter (where counts and sold), 0) - coalesce(sum(cost) filter (where counts and back), 0) as goods,
                   coalesce(sum(charge + pay) filter (where counts and (sold or refused)), 0) as courier,
                   count(*) filter (where not counts) as waits
              from known group by campaign_id
            SQL) as $found) {
            $rows[(int) $found->campaign_id] = [
                ...self::NOTHING, 'delivered' => (int) $found->delivered, 'back' => (int) $found->back, 'sales' => (int) $found->sales,
                'goods' => (int) $found->goods, 'courier' => (int) $found->courier, 'waits' => (int) $found->waits,
            ];
        }
        foreach (Order::query()->toBase()->where('created_at', '>=', $in->from)->where('created_at', '<', $in->to)->groupBy('campaign_id')
            ->selectRaw("campaign_id, count(*) as placed, count(*) filter (where state in ('new','confirmed','packed','sent')) as way")->get() as $found) {
            $rows[$id = (int) $found->campaign_id] ??= self::NOTHING;
            $rows[$id]['placed'] = (int) $found->placed;
            $rows[$id]['way'] = (int) $found->way;
        }
        foreach (AdDay::query()->toBase()->whereBetween('day', [$in->first, $in->last])->groupBy('campaign_id')->selectRaw('campaign_id, sum(amount) as amount')->get() as $found) {
            $rows[$id = (int) $found->campaign_id] ??= self::NOTHING;
            $rows[$id]['ads'] = (int) $found->amount;
        }

        $names = Campaign::query()->whereKey(array_filter(array_keys($rows)))->get()->keyBy('id');
        $all = [];
        foreach ($rows as $id => $one) {
            $campaign = $names->get($id);
            $one = [...self::NOTHING, ...$one];
            $all[] = ['id' => $campaign?->id, 'name' => $campaign?->name, 'place' => $campaign?->place, ...$one,
                'left' => $one['sales'] - $one['goods'] - $one['courier'] - $one['ads'], 'each' => $one['ads'] > 0 && $one['delivered'] > 0 ? intdiv($one['ads'], $one['delivered']) : null];
        }
        usort($all, fn (array $a, array $b) => [$a['id'] === null, $b['left'], $a['id']] <=> [$b['id'] === null, $a['left'], $b['id']]);

        return ['rows' => $all, 'other_ads' => (int) CostEntry::query()->where('kind', 'ads')->whereBetween('day', [$in->first, $in->last])->sum('amount')];
    }
}
