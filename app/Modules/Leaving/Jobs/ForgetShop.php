<?php

namespace App\Modules\Leaving\Jobs;

use App\Modules\Domains\Jobs\CloseOutside;
use App\Modules\Domains\Models\Domain;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/** Thirty days after closing. The database decides whether it is time; here only the doors outside are closed. */
final class ForgetShop implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1000;

    public function __construct(public readonly int $shopId)
    {
        $this->onConnection('slow');
    }

    public function handle(Tenant $tenant): void
    {
        $shop = Shop::query()->find($this->shopId);
        if ($shop === null) {
            return;
        }
        $tenant->run($shop, fn () => DB::transaction(function (): void {
            $domains = Domain::query()->where('went_outside', true)->get(['outside_id', 'host']);
            if (DB::scalar('select forget_shop(?)', [$this->shopId]) !== true) {
                return;
            }
            foreach ($domains as $domain) {
                CloseOutside::dispatch($domain->outside_id, $domain->host)->afterCommit();
            }
        }));
    }
}
