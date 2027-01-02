<?php

namespace App\Modules\Couriers\Jobs;

use App\Modules\Couriers\Enums\CourierName;
use App\Modules\Messages\OwnerSms;
use App\Modules\Shops\Models\Shop;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** The courier pays what it collects to this account. By SMS, because whoever sits at an open computer may not be the owner. */
final class TellOfAccount implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $shopId, public readonly CourierName $courier, public readonly string $end)
    {
        $this->onQueue('messages');
        $this->afterCommit();
    }

    public function handle(OwnerSms $owner): void
    {
        $shop = Shop::query()->find($this->shopId);
        $shop === null ?: $owner->send($shop, 'courier_account', ['shop' => $shop->slug, 'courier' => $this->courier->label(), 'end' => $this->end], warning: true);
    }
}
