<?php

namespace App\Modules\Profit;

use App\Support\Tenancy\Tenant;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * What an order brought and what it took. The month, the products, the missing list and
 * the order page all ask here, so they cannot say different things.
 *
 * sold      it reached the buyer in these days
 * back      it had reached the buyer and came back in these days
 * refused   it never reached the buyer and came back in these days
 * paid      what the buyer has paid ahead. For a refused parcel that is all the shop gets, unless it gives it back
 * cost      what its pieces were worth when they left; null when not all of them are known. Pieces that a
 *           buyer gave back at the door are not in it, they are in back_cost
 * total     what the buyer owes for what stayed there, less money that went back to a buyer who kept the goods
 * charge    the courier: what the payout says, else a person, else the courier's own word
 * pay       what the payment company kept of money paid ahead: its fee, and a discount of its own that the shop bears
 * counts    everything needed is known. What does not count is listed, never taken as zero
 */
final class Facts
{
    private const ORDERS = <<<'SQL'
        picked as materialized (
            select o.id, o.number, o.total, o.paid, o.state, o.delivered_at, o.ended_at, o.came_back, o.campaign_id, true as sold,
                   coalesce(o.state = 'returned' and o.ended_at >= :from2 and o.ended_at < :to2, false) as back, false as refused
              from orders o
             where o.shop_id = :shop1 and o.delivered_at >= :from1 and o.delivered_at < :to1
            union all
            select o.id, o.number, o.total, o.paid, o.state, o.delivered_at, o.ended_at, o.came_back, o.campaign_id, false, o.delivered_at is not null, o.delivered_at is null
              from orders o
             where o.shop_id = :shop2 and o.state = 'returned' and o.ended_at >= :from3 and o.ended_at < :to3
               and (o.delivered_at is null or o.delivered_at < :from4 or o.delivered_at >= :to4)
        )
        SQL;

    private const ONE = <<<'SQL'
        picked as materialized (
            select o.id, o.number, o.total, o.paid, o.state, o.delivered_at, o.ended_at, o.came_back, o.campaign_id, o.delivered_at is not null as sold,
                   o.state = 'returned' and o.delivered_at is not null as back, o.state = 'returned' and o.delivered_at is null as refused
              from orders o where o.shop_id = :shop1 and o.id = :order
        )
        SQL;

    private const KNOWN = <<<'SQL'
        , gone as materialized (
            select m.ref_id as order_id, m.variant_id, sum(-m.change) filter (where m.kind = 'sold') as quantity, sum(round(-m.change * m.worth)) filter (where m.kind = 'sold') as cost,
                   bool_or(m.worth is null) filter (where m.kind = 'sold') as unknown, sum(m.total_cost) filter (where m.kind = 'returned') as came_in
              from stock_moves m
             where m.shop_id = :shop3 and m.ref_type = 'order' and m.kind in ('sold','returned') and m.ref_id in (select id from picked)
             group by m.ref_id, m.variant_id
        ), pieces as (
            -- Once somebody has looked at them, the pieces that came back are worth what the shelf got for them.
            select g.order_id, g.variant_id, g.unknown, g.cost - b.worth as cost, b.worth as back_cost, p.came_back is not null as part, g.quantity > c.pieces as stayed
              from gone g join picked p on p.id = g.order_id
              cross join lateral (select coalesce((p.came_back->>g.variant_id::text)::int, 0) as pieces) c
              cross join lateral (select case when c.pieces = 0 then 0 else coalesce(g.came_in, trunc(g.cost * c.pieces / g.quantity)) end as worth) b
        ), costs as (
            select order_id, case when bool_or(unknown and stayed) then null else coalesce(sum(cost), 0) end as cost, sum(back_cost) as back_cost from pieces group by order_id
        ), charges as (
            select c.order_id, max(c.amount) filter (where c.source = 'payout') as payout, max(c.amount) filter (where c.source = 'person') as person
              from order_costs c where c.shop_id = :shop4 and c.order_id in (select id from picked) group by c.order_id
        ), fees as (
            select t.order_id, sum(t.amount - coalesce(t.credited, t.amount) + coalesce(t.fee, 0)) as pay
              from pay_tries t where t.shop_id = :shop7 and t.state = 'paid' and t.order_id in (select id from picked) group by t.order_id
        ), given as (
            -- Of a part the total goes down by itself, and an order that came back is turned round as a whole.
            -- A wrong tap that was put right moves the day of delivery, so the first time it was said counts.
            select y.order_id, -sum(y.amount) as given from order_payments y join picked p on p.id = y.order_id
             where y.shop_id = :shop8 and y.amount < 0 and y.created_at >= least(p.delivered_at, (select min(e.created_at) from order_events e where e.order_id = p.id and e.kind = 'delivered')) and p.state = 'delivered' and p.came_back is null group by y.order_id
        ), known as (
            select p.id, p.number, p.total - coalesce(g.given, 0) as total, p.paid, p.state, p.delivered_at, p.ended_at, p.came_back, p.campaign_id, p.sold, p.back, p.refused, k.cost, k.back_cost, coalesce(c.payout, c.person, w.charge) as charge, coalesce(t.pay, 0) as pay,
                   case when c.payout is not null then 'payout' when c.person is not null then 'person' when w.charge is not null then 'courier' end as source,
                   coalesce(c.payout, c.person, w.charge) is not null and (p.refused or k.cost is not null) as counts
              from picked p
              left join costs k on k.order_id = p.id
              left join charges c on c.order_id = p.id
              left join fees t on t.order_id = p.id
              left join given g on g.order_id = p.id
              left join parcels w on w.shop_id = :shop5 and w.order_id = p.id and w.state in ('booking','unsure','booked')
        )
        SQL;

    /** Each line of the orders that count, with its part of the money. The parts add up to the order. */
    private const LINES = <<<'SQL'
        , weighed as (
            select k.id, k.sold, k.back, k.refused, case when k.refused then k.paid else k.total end as total, k.charge + k.pay as charge, k.delivered_at, v.product_id, l.quantity - b.pieces as quantity, b.pieces as back_pieces, coalesce(p.cost, 0) as cost,
                   case when sum(l.price * (l.quantity - b.pieces)) over o = 0 then 1 else l.price * (l.quantity - b.pieces) end::numeric as weight,
                   row_number() over (partition by k.id order by l.price * (l.quantity - b.pieces) desc, l.id) as place
              from known k
              join order_lines l on l.shop_id = :shop6 and l.order_id = k.id
              join variants v on v.id = l.variant_id
              cross join lateral (select coalesce((k.came_back->>l.variant_id::text)::int, 0) as pieces) b
              left join pieces p on p.order_id = k.id and p.variant_id = l.variant_id
             where k.counts
            window o as (partition by k.id)
        ), parts as (
            select w.*, trunc(w.total * w.weight / sum(w.weight) over o) as sale_part, trunc(w.charge * w.weight / sum(w.weight) over o) as charge_part
              from weighed w window o as (partition by w.id)
        ), lines as (
            select p.*, sale_part + case when place = 1 then p.total - sum(sale_part) over o else 0 end as sale,
                   charge_part + case when place = 1 then p.charge - sum(charge_part) over o else 0 end as courier
              from parts p window o as (partition by p.id)
        )
        SQL;

    public function __construct(private readonly Tenant $tenant) {}

    /**
     * @param  string  $select  what to read from "known"
     * @param  array<string, mixed>  $more
     * @return list<stdClass>
     */
    public function orders(Period $in, string $select, array $more = []): array
    {
        return $this->ask('with '.self::ORDERS.self::KNOWN.' '.$select, [...$this->days($in), ...$more]);
    }

    /**
     * @param  string  $select  what to read from "lines"
     * @return list<stdClass>
     */
    public function lines(Period $in, string $select): array
    {
        return $this->ask('with '.self::ORDERS.self::KNOWN.self::LINES.' '.$select, [...$this->days($in), 'shop6' => $this->tenant->requireShopId()]);
    }

    /** One order, also before it has reached anybody. */
    public function order(int $id): ?stdClass
    {
        return $this->ask('with '.self::ONE.self::KNOWN.' select * from known', ['order' => $id])[0] ?? null;
    }

    /**
     * What the pieces of one order were worth when they left, and what the courier took for it. If
     * the buyer kept a part, only the pieces that came back.
     *
     * @return array{worth: array<int, int|null>, charge: int|null} worth by variant id; null when it is not known
     */
    public function goods(int $id): array
    {
        $worth = [];
        foreach ($this->ask('with '.self::ONE.self::KNOWN.' select variant_id, case when unknown then null when part then back_cost else cost end as cost from pieces', ['order' => $id]) as $row) {
            $worth[(int) $row->variant_id] = $row->cost === null ? null : (int) $row->cost;
        }
        $charge = $this->order($id)?->charge;

        return ['worth' => $worth, 'charge' => $charge === null ? null : (int) $charge];
    }

    /** @return array<string, mixed> */
    private function days(Period $in): array
    {
        [$from, $to] = [$in->from->format('Y-m-d H:i:sP'), $in->to->format('Y-m-d H:i:sP')];

        return ['shop2' => $this->tenant->requireShopId(), 'from1' => $from, 'to1' => $to, 'from2' => $from, 'to2' => $to, 'from3' => $from, 'to3' => $to, 'from4' => $from, 'to4' => $to];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return list<stdClass>
     */
    private function ask(string $sql, array $values): array
    {
        $shop = $this->tenant->requireShopId();

        return array_values(DB::select($sql, [...$values, 'shop1' => $shop, 'shop3' => $shop, 'shop4' => $shop, 'shop5' => $shop, 'shop7' => $shop, 'shop8' => $shop]));
    }
}
