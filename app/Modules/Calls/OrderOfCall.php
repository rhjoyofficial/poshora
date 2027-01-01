<?php

namespace App\Modules\Calls;

use App\Modules\Orders\Models\Order;
use Illuminate\Database\Eloquent\Builder;

/** About which order somebody calls: the newest that is on its way, otherwise the newest of the last month. */
final class OrderOfCall
{
    private const OPEN = ['new', 'confirmed', 'packed', 'sent'];

    public static function find(?string $phone): ?int
    {
        if ($phone === null) {
            return null;
        }
        $theirs = fn (): Builder => Order::query()->whereNull('binned_at')->where(fn (Builder $any) => $any->where('phone', $phone)->orWhere('phone2', $phone))->orderByDesc('id');

        return $theirs()->whereIn('state', self::OPEN)->value('id') ?? $theirs()->where('created_at', '>', now()->subDays(30))->value('id');
    }
}
