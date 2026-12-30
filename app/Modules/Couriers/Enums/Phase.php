<?php

namespace App\Modules\Couriers\Enums;

/** Where a parcel is, in our own words. Every courier has other names for these. */
enum Phase: string
{
    case Waiting = 'waiting';
    case Moving = 'moving';
    /** The rider says it was handed over. The courier has not agreed yet. */
    case Handed = 'handed';
    case Delivered = 'delivered';
    case Part = 'part';
    case Back = 'back';
    case Held = 'held';
    case Lost = 'lost';
    case Unknown = 'unknown';

    /** Nothing more is expected, so nobody asks again. */
    public function isLast(): bool
    {
        return in_array($this, [self::Delivered, self::Part, self::Back], true);
    }

    /** Somebody in the shop should look at it. */
    public function needsPerson(): bool
    {
        return in_array($this, [self::Part, self::Held, self::Lost, self::Unknown], true);
    }
}
