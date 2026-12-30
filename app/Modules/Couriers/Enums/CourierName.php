<?php

namespace App\Modules\Couriers\Enums;

enum CourierName: string
{
    case Steadfast = 'steadfast';
    case Pathao = 'pathao';
    case Redx = 'redx';

    public function label(): string
    {
        return match ($this) {
            self::Steadfast => 'Steadfast',
            self::Pathao => 'Pathao',
            self::Redx => 'RedX',
        };
    }

    /** @return list<string> what the seller copies from the courier's own panel */
    public function asksFor(): array
    {
        return match ($this) {
            self::Steadfast => ['api_key', 'secret_key'],
            self::Pathao => ['client_id', 'client_secret', 'username', 'password'],
            self::Redx => ['token'],
        };
    }

    /** They collect from a pickup place that is registered with them. */
    public function needsPlace(): bool
    {
        return $this !== self::Steadfast;
    }

    /** The delivery area is chosen from their own list. The others read it from the address. */
    public function needsArea(): bool
    {
        return $this === self::Redx;
    }

    /** They tell us about a parcel by the name we gave it. */
    public function findsByRef(): bool
    {
        return $this === self::Steadfast;
    }

    public function cancels(): bool
    {
        return $this !== self::Steadfast;
    }

    /** Where the buyer can follow the parcel. */
    public function follow(string $code): string
    {
        $code = rawurlencode($code);

        return match ($this) {
            self::Steadfast => "https://steadfast.com.bd/t/$code",
            self::Pathao => "https://merchant.pathao.com/tracking?consignment_id=$code",
            self::Redx => "https://redx.com.bd/track-parcel/?trackingId=$code",
        };
    }
}
