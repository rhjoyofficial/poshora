<?php

namespace App\Modules\Payouts\Actions;

use App\Modules\Couriers\Models\Parcel;
use App\Modules\Payouts\Charges;
use App\Modules\Payouts\Look;
use App\Modules\Payouts\Models\Payout;
use App\Modules\Payouts\Models\PayoutLine;
use App\Modules\Payouts\Pair;
use App\Modules\Payouts\PayoutRefused;
use App\Support\Audit\AuditLog;
use Illuminate\Support\Facades\DB;

/** From here the payment counts, just as it was seen. */
final class ClosePayout
{
    public function __construct(private readonly Look $look, private readonly Charges $charges, private readonly AuditLog $audit) {}

    /**
     * @param  string  $seen  the sign of what stood on the page
     *
     * @throws PayoutRefused
     */
    public function __invoke(int $id, string $seen): Payout
    {
        return DB::transaction(function () use ($id, $seen): Payout {
            // One payment after the other in a shop, so none counts a parcel that another one is just counting.
            DB::select("select pg_advisory_xact_lock(hashtext('payouts'), (select shop_id::int from payouts where id = ?))", [$id]);
            $payout = Payout::query()->lockForUpdate()->findOrFail($id);
            if ($payout->state !== 'open') {
                throw new PayoutRefused('closed');
            }
            $found = $this->look->at($payout);
            match (true) {
                ! $found->enough => throw new PayoutRefused('columns'),
                $found->pairs === [] => throw new PayoutRefused('empty'),
                $found->has('unread') => throw new PayoutRefused('unread'),
                ! hash_equals($found->sign(), $seen) => throw new PayoutRefused('changed'),
                default => null,
            };

            foreach (array_chunk($found->pairs, 500) as $some) {
                PayoutLine::query()->insert(array_map(fn (Pair $pair) => [
                    'shop_id' => $payout->getAttribute('shop_id'), 'payout_id' => $payout->id, 'place' => $pair->row->place, 'code' => $pair->row->code ?: null, 'about' => $pair->row->about ?: null,
                    'parcel_id' => $pair->parcel?->id, 'collected' => $pair->row->collected, 'charge' => $pair->row->charge, 'fee' => $pair->row->fee, 'paid' => $pair->row->paid,
                    'faults' => json_encode($pair->faults, JSON_THROW_ON_ERROR),
                ], $some));
            }
            $payout->update(['state' => 'closed', 'sheet' => null]);
            $this->charges->write(array_values(array_filter(array_map(fn (Pair $pair) => $pair->parcel?->id, $found->pairs))));
            // Now their orders wait for us. One that was taken off since we looked is not what the page showed.
            $with = array_values(array_filter(array_map(fn (Pair $pair) => $pair->parcel?->off === false ? $pair->parcel->id : null, $found->pairs)));
            foreach (array_chunk($with, 1000) as $some) {
                if (Parcel::query()->whereKey($some)->where('state', '<>', 'booked')->exists()) {
                    throw new PayoutRefused('changed');
                }
            }
            $this->audit->write('payout.closed', $payout, null, ['courier' => $payout->courier, 'reference' => $payout->reference, 'received' => $payout->received, 'lines' => count($found->pairs)]);

            return $payout->refresh();
        }, 3);
    }
}
