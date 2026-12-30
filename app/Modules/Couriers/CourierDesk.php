<?php

namespace App\Modules\Couriers;

use App\Modules\Couriers\Contracts\Courier;
use App\Modules\Couriers\Enums\CourierName;
use App\Modules\Couriers\Models\CourierAccount;
use App\Modules\Couriers\Outside\Pathao;
use App\Modules\Couriers\Outside\PracticeCourier;
use App\Modules\Couriers\Outside\Redx;
use App\Modules\Couriers\Outside\Steadfast;

/** Knows which couriers there are and who speaks to them. */
final class CourierDesk
{
    public function __construct(private readonly bool $practice = false) {}

    public function for(CourierName $name): Courier
    {
        return match (true) {
            $this->practice => new PracticeCourier($name),
            $name === CourierName::Steadfast => new Steadfast,
            $name === CourierName::Pathao => new Pathao,
            $name === CourierName::Redx => new Redx,
        };
    }

    /** Turned away without a reason: once more with nothing but the keys tells whether it is about them. */
    public function why(CourierAccount $account, CourierFailed $e): CourierFailed
    {
        if ($e->barred) {
            try {
                $this->for($account->courier)->check($account);
            } catch (CourierFailed $again) {
                return $again->why === 'keys' ? $again : $e;
            }
        }

        return $e;
    }

    /** @return list<CourierName> */
    public function offered(): array
    {
        return array_values(array_filter(CourierName::cases(), fn (CourierName $name) => in_array($name->value, (array) config('poshora.couriers.on'), true)));
    }
}
