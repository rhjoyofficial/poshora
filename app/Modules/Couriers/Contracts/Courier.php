<?php

namespace App\Modules\Couriers\Contracts;

use App\Modules\Couriers\Booking;
use App\Modules\Couriers\CourierFailed;
use App\Modules\Couriers\Models\CourierAccount;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Couriers\Said;

/** One courier. A new courier is a new class and nothing else. */
interface Courier
{
    /**
     * @return list<array{id: string, name: string}> pickup places, empty where they are not used
     *
     * @throws CourierFailed
     */
    public function check(CourierAccount $account): array;

    /** @throws CourierFailed */
    public function book(CourierAccount $account, Booking $booking): Said;

    /**
     * Null: they do not know it.
     *
     * @throws CourierFailed
     */
    public function ask(CourierAccount $account, Parcel $parcel): ?Said;

    /** @throws CourierFailed */
    public function cancel(CourierAccount $account, Parcel $parcel): void;

    /**
     * Delivery areas near an address, where the courier wants one chosen.
     *
     * @return list<array{id: string, name: string}>
     *
     * @throws CourierFailed
     */
    public function areas(CourierAccount $account, string $search): array;
}
