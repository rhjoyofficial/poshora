<?php

namespace App\Modules\Payouts;

use App\Support\Tenancy\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * What our own books say about parcels with a courier. The match of a file, the dues and
 * the order page all ask here, so they cannot say different things.
 */
final class Books
{
    /**
     * agreed     what the courier was going to take: a person's word, else the courier's own at booking
     * whole      a person said it
     * paid       in all closed payouts
     * let_go     what the shop has let go
     */
    private const PARCELS = <<<'SQL'
        select p.id, p.courier, p.code, p.outside_id, p.ref, p.collect, p.weight, o.id as order_id, o.number, o.name, o.state, o.delivered_at,
               o.delivered_at is not null and o.state in ('delivered','returned') as reached, o.state = 'returned' and o.delivered_at is null as refused,
               coalesce((select c.amount from order_costs c where c.order_id = p.order_id and c.source = 'person'), p.charge) as agreed,
               exists (select 1 from order_costs c where c.order_id = p.order_id and c.source = 'person') as whole,
               coalesce(l.lines, 0) as lines, coalesce(l.collected, 0) as collected, coalesce(l.charge, 0) as charge, coalesce(l.fee, 0) as fee, coalesce(l.paid, 0) as paid,
               coalesce((select sum(a.amount) from payout_accepts a where a.shop_id = p.shop_id and a.parcel_id = p.id), 0) as let_go
          from parcels p
          join orders o on o.id = p.order_id
          left join lateral (select count(*) as lines, sum(l.collected) as collected, sum(l.charge) as charge, sum(l.fee) as fee, sum(l.paid) as paid
                               from payout_lines l join payouts w on w.id = l.payout_id and w.state = 'closed'
                              where l.shop_id = p.shop_id and l.parcel_id = p.id) l on true
         where p.shop_id = ? and p.state = 'booked'
        SQL;

    public function __construct(private readonly Tenant $tenant) {}

    /**
     * @param  string  $where  more words for the question, with ? for each value
     * @param  list<mixed>  $values
     * @return array<int, Known> by parcel id
     */
    public function ask(string $where, array $values): array
    {
        $found = [];
        foreach (DB::select(self::PARCELS.' '.$where, [$this->tenant->requireShopId(), ...$values]) as $row) {
            $found[(int) $row->id] = Known::of($row);
        }

        return $found;
    }

    /**
     * Parcels of one courier that carry one of these names.
     *
     * @param  list<string>  $codes
     * @param  list<int>  $numbers  of orders
     * @return array<int, Known>
     */
    public function named(string $courier, array $codes, array $numbers): array
    {
        $found = [];
        foreach (array_chunk(array_values(array_unique($codes)), 1000) as $some) {
            $marks = implode(',', array_fill(0, count($some), '?'));
            $found += $this->ask("and lower(p.courier) = lower(?) and (upper(p.code) in ($marks) or upper(p.outside_id) in ($marks) or upper(p.ref) in ($marks))", [$courier, ...$some, ...$some, ...$some]);
        }
        foreach (array_chunk(array_values(array_unique($numbers)), 1000) as $some) {
            $found += $this->ask('and lower(p.courier) = lower(?) and o.number in ('.implode(',', array_fill(0, count($some), '?')).')', [$courier, ...$some]);
        }

        return $found;
    }

    /**
     * What is not even yet with a courier, or with all of them.
     *
     * @return array<int, Known>
     */
    public function open(?string $courier = null): array
    {
        $ended = "and o.state in ('delivered','returned')".($courier === null ? '' : ' and lower(p.courier) = lower(?)').' order by coalesce(o.delivered_at, o.ended_at), p.id';

        return array_filter($this->ask($ended, $courier === null ? [] : [$courier]), fn (Known $one) => $one->owed() !== 0 || $one->agreed === null && $one->lines === 0);
    }
}
