<?php

namespace App\Modules\Ads\Jobs;

use App\Modules\Ads\AdDesk;
use App\Modules\Ads\AdFailed;
use App\Modules\Ads\Models\AdAccount;
use App\Modules\Ads\Models\AdEvent;
use App\Modules\Ads\Sale;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tells one ad account about one order. The database hands each out once (ad_events_due).
 * If an answer gets lost it is told again with the same id, and they count that once.
 */
final class SendAdEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public readonly int $shopId, public readonly int $eventId)
    {
        $this->onQueue('default');
    }

    public function handle(Tenant $tenant, AdDesk $desk): void
    {
        $shop = Shop::query()->find($this->shopId);

        if ($shop !== null) {
            $tenant->run($shop, fn () => $this->send($desk, $shop));
        }
    }

    private function send(AdDesk $desk, Shop $shop): void
    {
        $event = AdEvent::query()->with('order')->where('state', 'sending')->find($this->eventId);
        $account = $event === null ? null : AdAccount::query()->where('place', $event->place)->whereNotNull('secret')->first();
        if ($event === null) {
            return;
        }
        // Who closed the shop has no more use for it, and the buyer is not told to anybody for nothing.
        if ($account === null || $shop->status === 'closed') {
            $event->done('failed');

            return;
        }

        try {
            $desk->for($event->place)->send($account, Sale::of($event->order, $event->visit ?? [], ShopFront::mine()->ads_match));
        } catch (AdFailed $e) {
            // Somebody who never took one order from us does not know this number or this key.
            $keys = $e->why === 'keys' || $e->why === 'refused' && $account->heard_at === null;
            if ($keys) {
                AdAccount::query()->whereKey($account->id)->where('updated_at', $account->getRawOriginal('updated_at'))->update(['state' => 'refused']);
            }
            // With new keys the waiting ones still go out.
            $keys || $e->why === 'away' ? $event->again() : $event->done('failed');

            return;
        } catch (Throwable $e) {
            // No text of the error: it can hold the phone or the key.
            Log::error('An ad account was not told', ['event' => $event->id, 'fault' => $e::class, 'at' => basename($e->getFile()).':'.$e->getLine()]);
            $event->again();

            return;
        }

        $event->done('sent');
        AdAccount::query()->whereKey($account->id)->update(['state' => 'ok', 'heard_at' => now()]);
    }
}
