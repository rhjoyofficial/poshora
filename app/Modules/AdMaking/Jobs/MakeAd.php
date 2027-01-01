<?php

namespace App\Modules\AdMaking\Jobs;

use App\Modules\AdMaking\Actions\BuildAd;
use App\Modules\AdMaking\Making;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Makes one ad, goes on where it stopped, or looks whether what was made is switched off. The row says when it is next, so two of these never work on the same one. */
final class MakeAd implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 240;

    public function __construct(public readonly int $shopId, public readonly int $adId)
    {
        $this->onQueue('default');
    }

    public function handle(Tenant $tenant, BuildAd $build): void
    {
        $shop = Shop::query()->find($this->shopId);
        if ($shop === null || ! Making::isOffered()) {
            return;
        }
        try {
            $tenant->run($shop, fn () => $build($shop, $this->adId));
        } catch (Throwable $e) {
            // No text of the error: it can hold the key. The clock takes it up again.
            Log::error('An ad was not made', ['ad' => $this->adId, 'fault' => $e::class, 'at' => basename($e->getFile()).':'.$e->getLine()]);
        }
    }
}
