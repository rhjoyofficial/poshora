<?php

namespace App\Modules\Leaving\Jobs;

use App\Modules\Messages\OwnerSms;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/** By SMS, because whoever sits at an open computer may not be the owner. */
final class TellOwner implements ShouldQueue
{
    use Queueable;

    // Perhaps it went out before the fault, and a second one costs money too.
    public int $tries = 1;

    /** @param 'data_asked'|'shop_closed'|'shop_closing' $what */
    public function __construct(public readonly int $shopId, public readonly string $what)
    {
        $this->onQueue('messages');
        $this->afterCommit();
    }

    public function handle(Tenant $tenant, OwnerSms $owner): void
    {
        $shop = Shop::query()->find($this->shopId);
        if ($shop === null || ($this->what !== 'data_asked' && $shop->closed_at === null)) {
            return;
        }
        // The clock comes by every day of the last week.
        $new = $this->what !== 'shop_closing'
            || $tenant->run($shop, fn () => DB::table('plan_warnings')->insertOrIgnore(['shop_id' => $shop->id, 'kind' => 'closing', 'about' => $shop->closed_at?->format('Y-m-d') ?? ''])) === 1;
        $day = $shop->closed_at?->copy()->addDays(Shop::DAYS_TO_TURN_BACK)->setTimezone('Asia/Dhaka')->format('j/n') ?? '';
        $new && $owner->send($shop, $this->what, ['shop' => $shop->slug, 'day' => $day], warning: $this->what !== 'shop_closing');
    }
}
