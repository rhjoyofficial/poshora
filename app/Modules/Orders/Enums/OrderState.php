<?php

namespace App\Modules\Orders\Enums;

enum OrderState: string
{
    case New = 'new';
    case Confirmed = 'confirmed';
    case Packed = 'packed';
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Returned = 'returned';
    case Cancelled = 'cancelled';

    /** @return list<self> the database has the same list and is the lock */
    public function next(): array
    {
        return match ($this) {
            self::New => [self::Confirmed, self::Cancelled],
            self::Confirmed => [self::Packed, self::Cancelled],
            self::Packed => [self::Sent, self::Confirmed, self::Cancelled],
            self::Sent => [self::Delivered, self::Returned],
            self::Delivered => [self::Returned, self::Sent],
            self::Returned => [self::Sent],
            self::Cancelled => [self::New],
        };
    }

    /** A wrong tap put right. It changes what the shop has sold, so not everybody may. */
    public function corrects(self $to): bool
    {
        return $to === self::Sent && in_array($this, [self::Delivered, self::Returned], true);
    }

    /** What the history calls this step. */
    public function step(self $to): string
    {
        return match (true) {
            $this->corrects($to) => 'corrected',
            $to === self::New => 'reopened',
            $this === self::Packed && $to === self::Confirmed => 'unpacked',
            default => $to->value,
        };
    }

    /** The buyer still waits for it and will pay at the door. */
    public function isUnderWay(): bool
    {
        return in_array($this, [self::New, self::Confirmed, self::Packed, self::Sent], true);
    }

    /** Goods, price and address can still be changed. */
    public function isOpen(): bool
    {
        return in_array($this, [self::New, self::Confirmed], true);
    }
}
