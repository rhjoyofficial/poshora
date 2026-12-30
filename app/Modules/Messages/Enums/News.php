<?php

namespace App\Modules\Messages\Enums;

use App\Modules\Orders\Enums\OrderState;

/** What a shop tells a buyer by SMS. */
enum News: string
{
    case Confirmed = 'confirmed';
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Ask = 'ask';

    /** @return list<OrderState> the states in which this is still news */
    public function states(): array
    {
        return match ($this) {
            self::Confirmed => [OrderState::Confirmed, OrderState::Packed],
            self::Sent => [OrderState::Sent],
            self::Delivered => [OrderState::Delivered],
            self::Ask => [OrderState::New],
        };
    }

    /** The column that says when it became news. */
    public function moment(): string
    {
        return match ($this) {
            self::Confirmed => 'confirmed_at',
            self::Sent => 'sent_at',
            self::Delivered => 'delivered_at',
            self::Ask => 'created_at',
        };
    }

    public static function of(OrderState $state): ?self
    {
        foreach (self::cases() as $news) {
            if (in_array($state, $news->states(), true)) {
                return $news;
            }
        }

        return null;
    }

    /** @return list<string> the places a text about this may have */
    public function places(): array
    {
        return match ($this) {
            self::Sent => ['shop', 'number', 'name', 'amount', 'link', 'code', 'phone'],
            default => ['shop', 'number', 'name', 'amount', 'link', 'phone'],
        };
    }
}
