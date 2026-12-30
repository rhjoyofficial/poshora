<?php

namespace App\Modules\Couriers;

use App\Modules\Couriers\Contracts\Courier;
use App\Modules\Couriers\Enums\CourierName;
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

    /** @return list<CourierName> */
    public function offered(): array
    {
        return array_values(array_filter(CourierName::cases(), fn (CourierName $name) => in_array($name->value, (array) config('poshora.couriers.on'), true)));
    }
}
