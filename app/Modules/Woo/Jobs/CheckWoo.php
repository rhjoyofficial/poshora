<?php

namespace App\Modules\Woo\Jobs;

use App\Modules\Shops\Models\Shop;
use App\Modules\Woo\Models\WooShop;
use App\Modules\Woo\WooFailed;
use App\Modules\Woo\WooHooks;
use App\Modules\Woo\WooLine;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** The keys have come. Tries them, and asks the shop to tell us about orders. */
final class CheckWoo implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 100;

    public function __construct(public readonly int $shopId, public readonly int $wooId) {}

    public function handle(Tenant $tenant, WooLine $line, WooHooks $hooks): void
    {
        $shop = Shop::query()->find($this->shopId);
        $shop === null || $tenant->run($shop, function () use ($line, $hooks): void {
            $woo = WooShop::query()->whereKey($this->wooId)->where('state', 'checks')->first();
            if ($woo === null) {
                return;
            }
            try {
                $line->ask($woo, 'GET', 'orders', ['per_page' => 1, '_fields' => 'id']);
                $hooks->set($woo);
            } catch (WooFailed $e) {
                if ($e->why === 'silent' && $this->job !== null && $this->attempts() < $this->tries) {
                    $this->release(30);

                    return;
                }
                $this->become($woo, 'stopped', $e->why);

                return;
            }
            $this->become($woo, 'on', null);
        });
    }

    /** The seller may have left in the meantime. Then there is nothing to change. */
    private function become(WooShop $woo, string $state, ?string $fault): void
    {
        WooShop::query()->whereKey($woo->id)->where('state', 'checks')->update(['state' => $state, 'fault' => $fault]);
    }
}
