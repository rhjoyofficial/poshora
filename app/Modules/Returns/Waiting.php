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
    /** @return Builder<Order> parcels that came back and were not opened */
    public static function toOpen(): Builder
    {
        return Order::query()->where('state', OrderState::Returned)->whereNotIn('id', ReturnCheck::query()->select('order_id'));
    }

    /** @return Builder<ReturnRequest> buyers who got no answer */
    public static function toAnswer(): Builder
    {
        return ReturnRequest::query()->where('state', 'open');
    }
}
