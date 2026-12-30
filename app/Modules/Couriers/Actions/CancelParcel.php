<?php

namespace App\Modules\Couriers\Actions;

use App\Modules\Couriers\CourierDesk;
use App\Modules\Couriers\CourierFailed;
use App\Modules\Couriers\Enums\Phase;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Couriers\ParcelRefused;
use App\Modules\Payouts\Books;

/** Takes a parcel back from the courier before a rider has picked it up. */
final class CancelParcel
{
    public function __construct(private readonly CourierDesk $desk, private readonly KeepAnswer $keep, private readonly Books $books) {}

    /**
     * @param  bool  $calledThem  the seller has cancelled it by phone, with a courier that takes it back no other way
     *
     * @throws ParcelRefused
     */
    public function __invoke(Parcel $parcel, bool $calledThem = false): void
    {
        $account = $parcel->account;
        if ($parcel->state !== 'booked') {
            throw new ParcelRefused('step');
        }
        // Looked at first, so that no courier is asked for nothing. What counts is the same look under the lock.
        if ($this->books->needs($parcel->id)) {
            throw new ParcelRefused('counted');
        }
        if ($account === null) {
            $this->keep->letGo($parcel->id);

            return;
        }
        if ($parcel->phase !== Phase::Waiting) {
            throw new ParcelRefused('moving');
        }

        if ($account->courier->cancels() === $calledThem) {
            throw new ParcelRefused('step');
        }
        if (! $calledThem) {
            try {
                $this->desk->for($account->courier)->cancel($account, $parcel);
            } catch (CourierFailed $e) {
                $e = $this->desk->why($account, $e);
                if ($e->why === 'keys') {
                    $this->keep->failed($parcel->id, $e);
                }
                // Not sure means: ask again soon, and let the answer decide.
                $parcel->newQuery()->whereKey($parcel->id)->update(['next_ask_at' => now()->addMinute()]);

                throw new ParcelRefused($e->why === 'keys' ? 'keys' : ($e->why === 'refused' ? 'moving' : 'away'));
            }
        }

        if (! $this->keep->letGo($parcel->id)) {
            throw new ParcelRefused('moving');
        }
    }
}
