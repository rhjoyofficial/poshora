<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Orders\Models\Order;
use App\Modules\Orders\TagNames;
use Illuminate\Support\Facades\DB;

/** Gives an order exactly these tags. */
final class TagOrder
{
    /** @param list<string> $names */
    public function __invoke(int $orderId, array $names): void
    {
        DB::transaction(function () use ($orderId, $names): void {
            $order = Order::query()->lockForUpdate()->findOrFail($orderId);
            $order->tags()->sync(TagNames::ids('order', $names));
        });
    }
}
