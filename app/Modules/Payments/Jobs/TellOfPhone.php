<?php

namespace App\Modules\Payments\Jobs;

use App\Modules\Messages\OwnerSms;
use App\Modules\Shops\Models\Shop;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** What this phone says counts as money, so the owner hears of every new one. */
final class TellOfPhone implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $shopId)
    {
        $this->onQueue('messages');
        $this->afterCommit();
    }

    public function handle(OwnerSms $owner): void
    {
        $shop = Shop::query()->find($this->shopId);
        // Not the name of the phone: whoever joined it has typed that.
        $shop === null ?: $owner->send($shop, 'pay_phone', ['shop' => $shop->slug], warning: true);
    }
}
