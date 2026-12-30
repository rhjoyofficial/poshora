<?php

namespace App\Modules\Couriers\Outside;

use App\Modules\Couriers\Booking;
use App\Modules\Couriers\Contracts\Courier;
use App\Modules\Couriers\CourierFailed;
use App\Modules\Couriers\Enums\CourierName;
use App\Modules\Couriers\Enums\Phase;
use App\Modules\Couriers\Models\CourierAccount;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Couriers\Said;

/**
 * Local work only: calls nobody. The end of the buyer's number decides what happens,
 * so every road can be walked by hand.
 *
 * ...11 is refused, ...12 answers too late but took it, ...13 never got it,
 * ...20 comes back, ...21 is taken in part, ...22 is held, all others arrive.
 */
final class PracticeCourier implements Courier
{
    public function __construct(private readonly CourierName $name) {}

    public function check(CourierAccount $account): array
    {
        if (in_array('wrong', $account->keys, true)) {
            throw new CourierFailed('keys');
        }

        return $this->name->needsPlace() ? [['id' => '101', 'name' => 'Mirpur 10'], ['id' => '102', 'name' => 'Dhanmondi 27']] : [];
    }

    public function book(CourierAccount $account, Booking $booking): Said
    {
        if ($this->name === CourierName::Redx && $booking->areaId === null) {
            throw new CourierFailed('refused', ['area']);
        }

        return match (substr($booking->phone, -2)) {
            '11' => throw new CourierFailed('refused', ['phone']),
            '12', '13' => throw new CourierFailed('unsure'),
            default => new Said('in_review', Phase::Waiting, 'P'.strtoupper(str_replace('-', '', $booking->ref)), 'P'.strtoupper(str_replace('-', '', $booking->ref)), 6000),
        };
    }

    public function ask(CourierAccount $account, Parcel $parcel): ?Said
    {
        $end = substr($parcel->order->phone, -2);
        if ($end === '13' && $parcel->outside_id === null) {
            return null;
        }

        return match (true) {
            $parcel->created_at->diffInSeconds(now()) < 60 => new Said('in_review', Phase::Waiting),
            $parcel->created_at->diffInSeconds(now()) < 120 => new Said('pending', Phase::Moving),
            $end === '20' => new Said('cancelled', Phase::Back),
            $end === '21' => new Said('partial_delivered', Phase::Part),
            $end === '22' => new Said('hold', Phase::Held),
            default => new Said('delivered', Phase::Delivered),
        };
    }

    public function cancel(CourierAccount $account, Parcel $parcel): void
    {
        if (! $this->name->cancels()) {
            throw new CourierFailed('refused');
        }
    }

    public function areas(CourierAccount $account, string $search): array
    {
        return $this->name === CourierName::Redx ? [['id' => '1', 'name' => "$search Sadar"], ['id' => '2', 'name' => "$search Bazar"]] : [];
    }
}
