<?php

namespace App\Modules\Couriers\Actions;

use App\Modules\Couriers\CourierDesk;
use App\Modules\Couriers\CourierFailed;
use App\Modules\Couriers\Enums\Phase;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Couriers\ParcelRefused;

/**
 * A person says that the courier does not have this parcel, or has it no more. Where the
 * courier can be asked, it is asked first: a wrong "no" would send a second parcel.
 */
final class NotThere
{
    public function __construct(private readonly CourierDesk $desk, private readonly KeepAnswer $keep) {}

    /** @throws ParcelRefused */
    public function __invoke(Parcel $parcel): void
    {
        $account = $parcel->account;
        $unsure = $parcel->state === 'unsure';
        if ($account === null || ! $unsure && ! $parcel->mayEnd()) {
            throw new ParcelRefused('step');
        }
        if ($account->state === 'ready' && $parcel->state !== 'booking' && (! $unsure || $account->courier->findsByRef())) {
            $theySaidSo = $this->askFirst($parcel, $unsure);
        }
        // Whatever anybody says: so soon after a lost answer it can still turn up.
        if ($unsure && ($parcel->called_at ?? $parcel->created_at)->diffInMinutes(now()) < KeepAnswer::SURE_AFTER) {
            throw new ParcelRefused('early');
        }
        $this->keep->gone($parcel->id, $theySaidSo ?? false);
    }

    /** @return bool whether the courier itself says that it does not have it */
    private function askFirst(Parcel $parcel, bool $unsure): bool
    {
        $account = $parcel->account;
        if ($account === null) {
            return false;
        }
        $askedAt = now();
        try {
            $said = $this->desk->for($account->courier)->ask($account, $parcel);
        } catch (CourierFailed $e) {
            $e = $this->desk->why($account, $e);
            if ($e->why === 'keys') {
                $this->keep->failed($parcel->id, $e);
            } elseif ($e->why !== 'refused' && $parcel->lastHeard()->diffInHours(now()) < 24) {
                throw new ParcelRefused('silent');
            }

            return false;
        }

        if ($said !== null) {
            $this->keep->said($parcel->id, $said, $askedAt);
            // A word that we do not know still means that they have it.
            if ($unsure || $said->phase !== Phase::Lost) {
                throw new ParcelRefused('is_there');
            }
        }

        return $said === null;
    }
}
