<?php

namespace App\Modules\Payouts;

use App\Support\Money;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Facades\DB;

/** Writes what the closed payouts say about the courier's charge into the books of the profit. */
final class Charges
{
    public function __construct(private readonly Tenant $tenant) {}

    /** @param list<int> $parcels all payouts of these parcels are added up anew, so it can run again at any time */
    public function write(array $parcels): void
    {
        $shop = $this->tenant->requireShopId();
        sort($parcels);
        foreach (array_chunk(array_values(array_unique($parcels)), 1000) as $some) {
            $marks = implode(',', array_fill(0, count($some), '?'));
            // What was let go never came. For the shop that is a cost of the courier, like the charge.
            DB::statement(<<<SQL
                with said as (
                    select p.shop_id, p.order_id, 'payout' as source, least(greatest(case when a.amount is null then l.took
                           when o.delivered_at is not null then p.collect - coalesce(l.paid, 0) else -coalesce(l.paid, 0) end, 0), ?) as amount, now() as made, now() as changed
                  from parcels p
                  join orders o on o.id = p.order_id
                  left join lateral (select sum(l.charge + l.fee) as took, sum(l.paid) as paid from payout_lines l join payouts w on w.id = l.payout_id and w.state = 'closed'
                                      where l.shop_id = p.shop_id and l.parcel_id = p.id) l on true
                  left join lateral (select sum(a.amount) as amount from payout_accepts a where a.shop_id = p.shop_id and a.parcel_id = p.id) a on true
                 where p.shop_id = ? and p.id in ($marks) and p.state = 'booked' and (l.took is not null or a.amount is not null)
                ), gone as (
                    delete from order_costs c where c.shop_id = ? and c.source = 'payout' and c.order_id in (select order_id from parcels where shop_id = ? and id in ($marks))
                       and not exists (select 1 from said s where s.order_id = c.order_id)
                )
                insert into order_costs (shop_id, order_id, source, amount, created_at, updated_at) select * from said
                    on conflict (order_id, source) do update set amount = excluded.amount, updated_at = excluded.updated_at where order_costs.amount <> excluded.amount
                SQL, [intdiv(Money::MOST, 1000), $shop, ...$some, $shop, $shop, ...$some]);
        }
    }
}
