<?php

namespace App\Modules\Payouts\Actions;

use App\Modules\Orders\Actions\History;
use App\Modules\Payouts\Charges;
use App\Modules\Payouts\Models\Payout;
use App\Modules\Payouts\PayoutRefused;
use App\Support\Audit\AuditLog;
use Illuminate\Support\Facades\DB;

/** A closed payment was wrong. It stays to be read and does not count any more. */
final class TurnPayout
{
    public function __construct(private readonly Charges $charges, private readonly AuditLog $audit) {}

    /** @throws PayoutRefused */
    public function __invoke(int $id, string $why): Payout
    {
        return DB::transaction(function () use ($id, $why): Payout {
            DB::select("select pg_advisory_xact_lock(hashtext('payouts'), (select shop_id::int from payouts where id = ?))", [$id]);
            $payout = Payout::query()->lockForUpdate()->findOrFail($id);
            if ($payout->state !== 'closed') {
                throw new PayoutRefused('changed');
            }
            $payout->update(['state' => 'turned', 'turned_why' => $why, 'turned_by' => History::person()]);
            $this->charges->write(array_values(array_map(intval(...), $payout->lines()->whereNotNull('parcel_id')->pluck('parcel_id')->all())));
            $this->audit->write('payout.turned', $payout, null, ['reference' => $payout->reference, 'why' => $why]);

            return $payout->refresh();
        }, 3);
    }
}
