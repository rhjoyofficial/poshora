<?php

namespace App\Modules\Orders\Enums;

/** What is going on inside a step. It moves no goods and no money, and goes with the next step. */
enum Mark: string
{
    case NoAnswer = 'no_answer';
    case Busy = 'busy';
    case Hold = 'hold';
    case ComingBack = 'coming_back';
    case Missing = 'missing';

    /** The database has the same rule and is the lock. */
    public function fits(OrderState $state): bool
    {
        return match ($this) {
            self::NoAnswer, self::Busy, self::Hold => $state->isOpen(),
            self::ComingBack, self::Missing => $state === OrderState::Sent,
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
