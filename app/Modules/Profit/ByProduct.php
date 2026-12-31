<?php

namespace App\Modules\Profit;

use App\Modules\Profit\Models\CostEntry;
use App\Support\Shares;

/** Which product brings money and which one eats it. All products together, less the ads that found none, are the orders of the month. */
final class ByProduct
{
    public function __construct(private readonly Facts $facts) {}

    /**
     * @return array{products: array<int, array{pieces: int, back: int, sales: int, goods: int, courier: int, ads: int, left: int}>, ads_left: int}
     *                                                                                                                                              product id => its month; ads_left: ads of days on which nothing was delivered
     */
    public function of(Period $in): array
    {
        $rows = $this->facts->lines($in, <<<'SQL'
            select product_id, case when sold then to_char(delivered_at at time zone 'Asia/Dhaka', 'YYYY-MM-DD') end as day,
                   coalesce(sum(quantity) filter (where sold), 0) as pieces,
                   coalesce(sum(quantity) filter (where back or refused), 0) + coalesce(sum(back_pieces) filter (where sold), 0) as back,
                   coalesce(sum(sale) filter (where sold), 0) as sold_for,
                   coalesce(sum(sale) filter (where back), 0) - coalesce(sum(sale) filter (where refused), 0) as sale_back,
                   coalesce(sum(cost) filter (where sold), 0) - coalesce(sum(cost) filter (where back), 0) as goods,
                   coalesce(sum(courier) filter (where sold or refused), 0) as courier
              from lines group by 1, 2
            SQL);

        $products = [];
        $perDay = [];
        foreach ($rows as $row) {
            $id = (int) $row->product_id;
            $products[$id] ??= self::EMPTY;
            $products[$id]['pieces'] += (int) $row->pieces;
            $products[$id]['back'] += (int) $row->back;
            $products[$id]['sales'] += (int) $row->sold_for - (int) $row->sale_back;
            $products[$id]['goods'] += (int) $row->goods;
            $products[$id]['courier'] += (int) $row->courier;
            if ($row->day !== null) {
                $perDay[$row->day][$id] = (int) $row->sold_for;
            }
        }

        $nobody = 0;
        $ads = CostEntry::query()->toBase()->where('kind', 'ads')->whereBetween('day', [$in->first, $in->last])
            ->groupBy('day', 'product_id')->havingRaw('sum(amount) <> 0')->selectRaw('day, product_id, sum(amount) as amount')->orderBy('day')->get();
        foreach ($ads as $ad) {
            if ($ad->product_id !== null) {
                $products[(int) $ad->product_id] ??= self::EMPTY;
                $products[(int) $ad->product_id]['ads'] += (int) $ad->amount;

                continue;
            }
            $sold = $perDay[$ad->day] ?? [];
            ksort($sold);
            $nobody += $sold === [] ? (int) $ad->amount : 0;
            foreach (Shares::of((int) $ad->amount, $sold) as $id => $part) {
                $products[$id] ??= self::EMPTY;
                $products[$id]['ads'] += $part;
            }
        }

        foreach ($products as $id => $row) {
            $products[$id]['left'] = $row['sales'] - $row['goods'] - $row['courier'] - $row['ads'];
        }

        return ['products' => $products, 'ads_left' => $nobody];
    }

    private const EMPTY = ['pieces' => 0, 'back' => 0, 'sales' => 0, 'goods' => 0, 'courier' => 0, 'ads' => 0, 'left' => 0];
}
