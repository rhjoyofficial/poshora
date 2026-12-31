<?php

namespace App\Modules\Returns;

use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Returns\Models\ReturnCheck;
use App\Modules\Returns\Models\ReturnRequest;
use Illuminate\Database\Eloquent\Builder;

/** What stands still until somebody of the shop does something. */
final class Waiting
{
    /** @return Builder<Order> parcels that came back, and those of which a part did */
    public static function back(): Builder
    {
        return Order::query()->where(fn (Builder $either) => $either->where('state', OrderState::Returned)->orWhereNotNull('came_back'));
    }

    /** @return Builder<Order> those that were not opened */
    public static function toOpen(): Builder
    {
        return self::back()->whereNotIn('id', ReturnCheck::query()->select('order_id'));
    }

    /** @return Builder<ReturnRequest> buyers who got no answer */
    public static function toAnswer(): Builder
    {
        return ReturnRequest::query()->where('state', 'open');
    }
}
