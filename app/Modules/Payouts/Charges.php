<?php

namespace App\Modules\Payouts;

use App\Modules\Couriers\Models\Parcel;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Support\Money;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Facades\DB;

/** Writes what the closed payouts say about the courier's charge into the books of the profit. */
final class Charges
{
    /** What can happen to an order that changes what its courier may take. */
    private const TURNS = ['delivered', 'returned', 'corrected', 'part', 'charge', 'booked', 'parcel_off', 'parcel_over'];

    public function __construct(private readonly Tenant $tenant, private readonly Books $books) {}

    /** @param list<int> $parcels */
    public function write(array $parcels): void
    {
        foreach (array_chunk(array_values(array_unique($parcels)), 1000) as $some) {
            $this->orders(array_values(array_map(intval(...), Parcel::query()->whereKey($some)->distinct()->pluck('order_id')->all())));
        }
    }

    /** An order that moves after its payment is reckoned again. */
    public function follow(OrderEvent $event): void
    {
        if (in_array($event->kind, self::TURNS, true) && DB::selectOne(<<<'SQL'
            select 1 from parcels p where p.shop_id = ? and p.order_id = ?
               and (exists (select 1 from payout_lines l where l.shop_id = p.shop_id and l.parcel_id = p.id) or exists (select 1 from payout_accepts a where a.shop_id = p.shop_id and a.parcel_id = p.id))
             limit 1
            SQL, [$this->tenant->requireShopId(), $event->order_id]) !== null) {
            $this->orders([$event->order_id]);
        }
    }

    /** @param list<int> $ids all payouts of these orders are added up anew, so it can run again at any time */
    private function orders(array $ids): void
    {
        if ($ids === []) {
            return;
        }
        // An order that moves at this moment is waited for, and one that moves later finds what is written here.
        sort($ids);
        Order::query()->toBase()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id');

        $of = [];
        foreach ($this->books->ask('and k.order_id in ('.implode(',', array_fill(0, count($ids), '?')).')', $ids) as $one) {
            // One that was taken off costs only what a payment took for it.
            if (! $one->off || $one->lines > 0 || $one->letGo > 0) {
                $of[$one->orderId][] = $one;
            }
        }
        $rows = [];
        foreach ($of as $order => $parcels) {
            if (array_filter($parcels, fn (Known $one) => $one->lines > 0 || $one->letGo > 0) !== []) {
                $cost = array_sum(array_map(fn (Known $one) => $one->cost(), $parcels));
                $rows[] = ['shop_id' => $this->tenant->requireShopId(), 'order_id' => $order, 'source' => 'payout', 'amount' => min($cost, intdiv(Money::MOST, 1000)), 'created_at' => now(), 'updated_at' => now()];
            }
        }
        DB::table('order_costs')->where(['shop_id' => $this->tenant->requireShopId(), 'source' => 'payout'])->whereIn('order_id', array_values(array_diff($ids, array_column($rows, 'order_id'))))->delete();
        DB::table('order_costs')->upsert($rows, ['order_id', 'source'], ['amount', 'updated_at']);
    }
}
