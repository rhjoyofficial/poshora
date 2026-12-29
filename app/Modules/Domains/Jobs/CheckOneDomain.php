<?php

namespace App\Modules\Domains\Jobs;

use App\Modules\Domains\Actions\CheckDomain;
use App\Modules\Domains\Models\Domain;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class CheckOneDomain implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public readonly int $shopId, public readonly int $domainId) {}

    public function handle(Tenant $tenant, CheckDomain $check): void
    {
        $shop = Shop::query()->find($this->shopId);

        if ($shop === null) {
            return;
        }

        $tenant->run($shop, function () use ($shop, $check): void {
            $domain = Domain::query()->find($this->domainId);

            // A name that was lost is still looked at for some days. One that was given up is not.
            if ($domain !== null && ($domain->state !== 'failed' || $domain->next_check_at !== null)) {
                $check($domain, $shop);
            }
        });
    }
}
