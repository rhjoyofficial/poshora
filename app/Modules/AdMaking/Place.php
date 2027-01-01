<?php

namespace App\Modules\AdMaking;

/** Who sees the ad: everybody in the country, or people around one large city. */
enum Place: string
{
    case All = 'all';
    case Dhaka = 'dhaka';
    case Chattogram = 'chattogram';
    case Rajshahi = 'rajshahi';
    case Khulna = 'khulna';
    case Sylhet = 'sylhet';
    case Barishal = 'barishal';
    case Rangpur = 'rangpur';
    case Mymensingh = 'mymensingh';

    /** Kilometres around the middle of the city. */
    public const AROUND = 40;

    /** @return array<string, mixed> */
    public function geo(): array
    {
        $middle = match ($this) {
            self::All => null,
            self::Dhaka => [23.8103, 90.4125], self::Chattogram => [22.3569, 91.7832], self::Rajshahi => [24.3745, 88.6042], self::Khulna => [22.8456, 89.5403],
            self::Sylhet => [24.8949, 91.8687], self::Barishal => [22.7010, 90.3535], self::Rangpur => [25.7439, 89.2752], self::Mymensingh => [24.7471, 90.4203],
        };

        return $middle === null ? ['countries' => ['BD']] : ['custom_locations' => [['latitude' => $middle[0], 'longitude' => $middle[1], 'radius' => self::AROUND, 'distance_unit' => 'kilometer']]];
    }
}
