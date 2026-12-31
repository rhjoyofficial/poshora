<?php

namespace App\Modules\Profit;

use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Profit\Models\CostEntry;
use App\Modules\Stock\Models\Move;

/** The days as a shopkeeper writes them: what came in, one line for each thing that is taken off, what is left. */
final class Khata
{
    public function __construct(private readonly Facts $facts) {}

    /**
     * @return array{delivered: int, sales: int, goods: int, courier: int, pay: int, back_orders: int, back: int, refused_orders: int, refused: int, kept: int,
     *     damaged: int, costs: array<value-of<CostEntry::KINDS>, int>, left: int, on_the_way: array{orders: int, total: int},
     *     missing: array{cost: int, charge: int, damaged: int}, unchecked: array{orders: int, worth: int}}
     */
    public function of(Period $in): array
    {
        $row = $this->facts->orders($in, <<<'SQL'
            select count(*) filter (where counts and sold) as delivered,
                   coalesce(sum(total) filter (where counts and sold), 0) as sales,
                   coalesce(sum(cost) filter (where counts and sold), 0) as goods,
                   coalesce(sum(charge) filter (where counts and sold), 0) as courier,
                   coalesce(sum(pay) filter (where counts and (sold or refused)), 0) as pay,
                   count(*) filter (where counts and back) as back_orders,
                   coalesce(sum(total - cost) filter (where counts and back), 0) as back,
                   count(*) filter (where counts and refused) as refused_orders,
                   coalesce(sum(charge) filter (where counts and refused), 0) as refused,
                   coalesce(sum(paid) filter (where counts and refused), 0) as kept,
                   count(*) filter (where not refused and cost is null) as no_cost,
                   count(*) filter (where charge is null and (refused or cost is not null)) as no_charge,
                   count(*) filter (where unchecked) as unchecked_orders,
                   coalesce(sum(case when came_back is null then cost else back_cost end) filter (where unchecked), 0) as unchecked_worth
              from (select known.*, (back or refused or came_back is not null) and not exists (select 1 from return_checks r where r.order_id = known.id) as unchecked from known) known
            SQL)[0];
        $goods = Move::query()->toBase()->whereIn('kind', ['damaged', 'lost'])->where('created_at', '>=', $in->from)->where('created_at', '<', $in->to)
            ->selectRaw('coalesce(sum(round(-change * worth)), 0) as gone, count(distinct variant_id) filter (where worth is null) as unknown')->first();
        $spent = CostEntry::query()->toBase()->whereBetween('day', [$in->first, $in->last])->groupBy('kind')->selectRaw('kind, sum(amount) as amount')->pluck('amount', 'kind');
        $way = Order::query()->toBase()->whereIn('state', ['confirmed', 'packed', 'sent'])->selectRaw('count(*) as orders, coalesce(sum(total), 0) as total')->first();

        // The company keeps its fee also when the order never left and all the money went back.
        $lost = (int) PayTry::query()->toBase()->where('state', 'paid')->where('paid_at', '>=', $in->from)->where('paid_at', '<', $in->to)
            ->whereIn('order_id', Order::withBinned()->where('state', 'cancelled')->select('id'))->selectRaw('coalesce(sum(amount - coalesce(credited, amount) + coalesce(fee, 0)), 0) as pay')->value('pay');

        $costs = [];
        foreach (CostEntry::KINDS as $kind) {
            $costs[$kind] = (int) ($spent[$kind] ?? 0);
        }
        $costs['ads'] += AdCosts::ofCampaigns($in);
        $damaged = (int) ($goods->gone ?? 0);

        return [
            'delivered' => (int) $row->delivered, 'sales' => (int) $row->sales, 'goods' => (int) $row->goods, 'courier' => (int) $row->courier, 'pay' => (int) $row->pay + $lost,
            'back_orders' => (int) $row->back_orders, 'back' => (int) $row->back, 'refused_orders' => (int) $row->refused_orders, 'refused' => (int) $row->refused, 'kept' => (int) $row->kept,
            'damaged' => $damaged, 'costs' => $costs,
            'left' => (int) $row->sales - (int) $row->goods - (int) $row->courier - (int) $row->pay - $lost - (int) $row->back - (int) $row->refused + (int) $row->kept - $damaged - array_sum($costs),
            'on_the_way' => ['orders' => (int) ($way->orders ?? 0), 'total' => (int) ($way->total ?? 0)],
            'missing' => ['cost' => (int) $row->no_cost, 'charge' => (int) $row->no_charge, 'damaged' => (int) ($goods->unknown ?? 0)],
            // Counted as if they were all good, until somebody has opened the parcel.
            'unchecked' => ['orders' => (int) $row->unchecked_orders, 'worth' => (int) $row->unchecked_worth],
        ];
    }
}
