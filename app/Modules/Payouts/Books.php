<?php

namespace App\Modules\Payouts;

use App\Support\Tenancy\Tenant;
use Illuminate\Support\Facades\DB;
use stdClass;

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
        return $this->uneven($courier, '');
    }

    /**
     * Those of them that a closed payout or a person of the shop has touched. They are few, and only Known
     * can say what is left. All others are in untouched().
     *
     * @return array<int, Known>
     */
    public function touched(?string $courier = null): array
    {
        return $this->uneven($courier, ' and k.id in (select l.parcel_id from payout_lines l where l.shop_id = current_shop() union select a.parcel_id from payout_accepts a where a.shop_id = current_shop()) and (k.lines > 0 or exists (select 1 from payout_accepts a where a.shop_id = current_shop() and a.parcel_id = k.id))');
    }

    /**
     * Delivered or come back, and nobody has paid or said anything yet. A shop that never enters its payouts
     * has all its parcels here, so the database adds them up: what was to be taken, less what was agreed.
     *
     * @return list<array{courier: string, owed: int, parcels: int, take_off: int, unsaid: int, oldest: int|null, late: int, rows: int}>
     */
    public function untouched(?string $courier = null): array
    {
        $today = now()->setTimezone('Asia/Dhaka')->toDateString();
        [$from, $values] = $this->nobody($courier);

        return array_map(fn (stdClass $row) => [
            'courier' => (string) $row->courier, 'owed' => (int) $row->owed, 'parcels' => (int) $row->parcels, 'take_off' => (int) $row->take_off,
            'unsaid' => (int) $row->unsaid, 'oldest' => $row->oldest === null ? null : (int) $row->oldest, 'late' => (int) $row->late, 'rows' => (int) $row->rows,
        ], array_values(DB::select(<<<SQL
            select min(courier) as courier, count(*) as rows, sum(owed) as owed, count(*) filter (where reached and owed > 0) as parcels,
                   coalesce(-sum(owed) filter (where not reached), 0) as take_off, count(*) filter (where agreed is null) as unsaid,
                   max(days) filter (where reached and owed > 0) as oldest, coalesce(sum(owed) filter (where reached and owed > 0 and days > 7), 0) as late
              from (select n.*, ?::date - (n.delivered_at at time zone 'Asia/Dhaka')::date as days from ($from) n) x
             group by lower(courier)
            SQL, [$today, ...$values])));
    }

    /**
     * The first of them, the longest waiting before the others.
     *
     * @return array<int, Known>
     */
    public function firstUntouched(string $courier, int $most): array
    {
        [$from, $values] = $this->nobody($courier);
        $ids = array_map(fn (stdClass $row) => (int) $row->id, array_values(DB::select("select id from ($from) n order by coalesce(delivered_at, ended_at), id limit ?", [...$values, $most])));

        return $ids === [] ? [] : $this->ask('and k.id in ('.implode(',', array_fill(0, count($ids), '?')).')', $ids);
    }

    /** @return array{string, list<mixed>} */
    private function nobody(?string $courier): array
    {
        $shop = $this->tenant->requireShopId();

        return [<<<'SQL'
            select * from (
            select p.id, p.courier, o.delivered_at, o.ended_at, o.delivered_at is not null as reached, coalesce(c.amount, p.charge) as agreed,
                   case when o.delivered_at is not null then coalesce(o.took, p.collect) else 0 end - coalesce(c.amount, p.charge, 0) as owed
              from parcels p
              join orders o on o.id = p.order_id and o.shop_id = p.shop_id
              left join order_costs c on c.shop_id = p.shop_id and c.order_id = p.order_id and c.source = 'person'
             where p.shop_id = ? and p.state = 'booked' and o.state in ('delivered','returned')
               and not exists (select 1 from payout_lines l join payouts w on w.id = l.payout_id and w.state = 'closed' where l.shop_id = p.shop_id and l.parcel_id = p.id)
               and not exists (select 1 from payout_accepts a where a.shop_id = p.shop_id and a.parcel_id = p.id)
            ) m where (m.owed <> 0 or m.agreed is null)
            SQL.($courier === null ? '' : ' and lower(m.courier) = lower(?)'), $courier === null ? [$shop] : [$shop, $courier]];
    }

    /** @return array<int, Known> */
    private function uneven(?string $courier, string $only): array
    {
        // Most parcels are long even: all was collected and paid, for no more than was agreed. The database
        // leaves those out, so a shop with years of parcels opens as fast as a new one. The rest is for Known.
        $open = <<<'SQL'
            and (k.state in ('delivered','returned') and k.parcel_state = 'booked' or k.refused and k.lines > 0)
            and not (k.charged and k.let_go = 0 and k.charge >= 0 and k.fee >= 0 and k.paid = k.collected - k.charge - k.fee
                     and k.collected = case when k.reached then k.collect else 0 end
                     and (k.agreed is null or k.charge + k.fee <= k.agreed or k.charge <= k.agreed and k.fee <= 100 * ceil(k.collected * ? / 10000.0)))
            SQL;
        $open .= $only;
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
