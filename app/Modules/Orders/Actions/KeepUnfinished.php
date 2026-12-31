<?php

namespace App\Modules\Orders\Actions;

use App\Modules\Orders\Basket;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\UnfinishedOrder;
use Illuminate\Support\Facades\DB;

/** Remembers a checkout that somebody may leave, unless the order is already made. */
final class KeepUnfinished
{
    public function __invoke(string $onceKey, string $phone, ?string $name, ?string $address, Basket $basket): void
    {
        DB::transaction(function () use ($onceKey, $phone, $name, $address, $basket): void {
            PlaceOrder::alone($onceKey);

            if (Order::withBinned()->where('once_key', $onceKey)->doesntExist()) {
                UnfinishedOrder::query()->updateOrCreate(['once_key' => $onceKey], [
                    'phone' => $phone, 'name' => $name, 'address' => $address, 'basket' => $basket->lines,
                ]);
            }
        });
    }
}
