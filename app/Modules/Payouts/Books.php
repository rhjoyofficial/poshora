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
     * collect    what the rider was to take, or what a person said that was taken for a part
     * agreed     what the courier was going to take: a person's word, else the courier's own at booking.
     *            A person speaks of the order, so of the parcel that went last
     * whole      a person said it
     * paid       in all closed payouts
     * let_go     what the shop has let go
     */
    private const PARCELS = <<<'SQL'
        select * from (
        select p.id, p.courier, p.code, p.outside_id, p.ref, case when p.state = 'booked' and o.took is not null then o.took else p.collect end as collect, p.state as parcel_state, o.id as order_id, o.number, o.name, o.state, o.delivered_at, o.ended_at,
               p.state = 'booked' and o.delivered_at is not null and o.state in ('delivered','returned') as reached,
               p.state = 'cancelled' or o.state = 'returned' and o.delivered_at is null as refused,
               coalesce(c.amount, p.charge) as agreed, c.amount is not null as whole,
               coalesce(l.lines, 0) as lines, coalesce(l.charged, false) as charged, coalesce(l.collected, 0) as collected, coalesce(l.charge, 0) as charge, coalesce(l.fee, 0) as fee, coalesce(l.paid, 0) as paid,
               coalesce((select sum(a.amount) from payout_accepts a where a.shop_id = p.shop_id and a.parcel_id = p.id), 0) as let_go
          from parcels p
          join orders o on o.id = p.order_id
          left join order_costs c on c.shop_id = p.shop_id and c.order_id = p.order_id and c.source = 'person' and p.state = 'booked'
          left join lateral (select count(*) as lines, bool_or(l.charge <> 0) as charged, sum(l.collected) as collected, sum(l.charge) as charge, sum(l.fee) as fee, sum(l.paid) as paid
                               from payout_lines l join payouts w on w.id = l.payout_id and w.state = 'closed'
                              where l.shop_id = p.shop_id and l.parcel_id = p.id) l on true
         where p.shop_id = ? and p.state in ('booked','cancelled')
        ) k where true
        SQL;

    public function __construct(private readonly Tenant $tenant) {}

    /**
     * Parcels that were taken off are here too: a charge can still come for them.
     *
     * @param  string  $where  more words for the question about k, with ? for each value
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
            $found += $this->ask("and lower(k.courier) = lower(?) and (upper(k.code) in ($marks) or upper(k.outside_id) in ($marks) or upper(k.ref) in ($marks))", [$courier, ...$some, ...$some, ...$some]);
        }
        foreach (array_chunk(array_values(array_unique($numbers)), 1000) as $some) {
            $found += $this->ask('and lower(k.courier) = lower(?) and k.number in ('.implode(',', array_fill(0, count($some), '?')).')', [$courier, ...$some]);
        }

        return $found;
    }

    /**
     * What is not even yet with a courier, or with all of them. A parcel that was taken off is here when
     * a payment named it, also when its order was cancelled.
     *
     * @return array<int, Known>
     */
    public function open(?string $courier = null): array
    {
        // Most parcels are long even: all was collected and paid, for no more than was agreed. The database
        // leaves those out, so a shop with years of parcels opens as fast as a new one. The rest is for Known.
        $open = <<<'SQL'
            and (k.state in ('delivered','returned') and k.parcel_state = 'booked' or k.refused and k.lines > 0)
            and not (k.charged and k.let_go = 0 and k.charge >= 0 and k.fee >= 0 and k.paid = k.collected - k.charge - k.fee
                     and k.collected = case when k.reached then k.collect else 0 end
                     and (k.agreed is null or k.charge + k.fee <= k.agreed or k.charge <= k.agreed and k.fee <= 100 * ceil(k.collected * ? / 10000.0)))
            SQL;
        $values = [config()->integer('poshora.payouts.cash_fee')];
        if ($courier !== null) {
            $open .= ' and lower(k.courier) = lower(?)';
            $values[] = $courier;
        }

        return array_filter($this->ask($open.' order by coalesce(k.delivered_at, k.ended_at), k.id', $values), fn (Known $one) => $one->owed() !== 0 || $one->agreed === null && $one->lines === 0);
    }

    /** Whether a payment that counts, or a rest that was let go, needs this parcel to stay with its order. */
    public function needs(int $parcel): bool
    {
        $one = $this->ask('and k.id = ?', [$parcel])[$parcel] ?? null;

        return $one !== null && ($one->letGo > 0 || $one->lines > 0 && ($one->reached || $one->refused || $one->collected !== 0));
    }
}
