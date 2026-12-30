<?php

namespace App\Modules\Payouts\Actions;

use App\Modules\Couriers\Models\Parcel;
use App\Modules\Orders\Actions\History;
use App\Modules\Orders\Models\Order;
use App\Modules\Payouts\Books;
use App\Modules\Payouts\Charges;
use App\Modules\Payouts\Models\PayoutAccept;
use App\Modules\Payouts\PayoutRefused;
use App\Support\Audit\AuditLog;
use Illuminate\Support\Facades\DB;

/** The courier will not give the rest for this parcel, and the shop leaves it at that. It becomes a cost. */
final class LetGo
{
    public function __construct(private readonly Books $books, private readonly Charges $charges, private readonly AuditLog $audit) {}

    /**
     * @param  int  $seen  what stood on the page as still to come
     *
     * @throws PayoutRefused
     */
    public function __invoke(int $parcelId, int $seen, string $why): void
    {
        DB::transaction(function () use ($parcelId, $seen, $why): void {
            DB::select("select pg_advisory_xact_lock(hashtext('payouts'), (select shop_id::int from parcels where id = ?))", [$parcelId]);
            // The order first and the parcel second, as everywhere.
            Order::query()->lockForUpdate()->findOrFail(Parcel::query()->findOrFail($parcelId)->order_id);
            Parcel::query()->lockForUpdate()->findOrFail($parcelId);
            $owed = ($this->books->ask('and k.id = ?', [$parcelId])[$parcelId] ?? null)?->owed() ?? 0;
            if ($owed <= 0 || $owed !== $seen) {
                throw new PayoutRefused('changed');
            }
            $made = PayoutAccept::query()->create(['parcel_id' => $parcelId, 'amount' => $owed, 'why' => $why, 'by_name' => History::person()]);
            $this->charges->write([$parcelId]);
            $this->audit->write('payout.let_go', $made, null, ['parcel' => $parcelId, 'amount' => $owed, 'why' => $why]);
        }, 3);
    }
}
