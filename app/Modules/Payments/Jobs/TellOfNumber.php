<?php

namespace App\Modules\Payments\Jobs;

use App\Modules\Messages\OwnerSms;
use App\Modules\Shops\Models\Shop;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** By SMS, because whoever sits at an open computer may not be the owner, and the money would go to them. */
final class TellOfNumber implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $shopId, public readonly string $how, public readonly string $end)
    {
        $this->onQueue('messages');
        $this->afterCommit();
    }

    public function handle(OwnerSms $owner): void
    {
        $shop = Shop::query()->find($this->shopId);
        // The names of the wallets are the same in both languages.
        $shop === null ?: $owner->send($shop, 'pay_number', ['shop' => $shop->slug, 'how' => trans("payments.ways.$this->how", [], 'en'), 'end' => $this->end], warning: true);
    }
}
