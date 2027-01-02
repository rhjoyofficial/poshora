<?php

namespace App\Modules\Leaving\Jobs;

use App\Modules\Domains\Jobs\CloseOutside;
use App\Modules\Domains\Models\Domain;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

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
        $tenant->run($shop, fn () => DB::transaction(function () use ($shop): void {
            $files = DB::table('exports')->whereNotNull('name')->pluck('name')->all();
            $domains = Domain::query()->where('went_outside', true)->get(['outside_id', 'host']);
            if (DB::scalar('select forget_shop(?)', [$this->shopId]) !== true) {
                return;
            }
            // An old backup still holds this shop. This list is no part of the database, so server/restore.sh can
            // delete the shop again. The time goes with the number, for after a restore numbers are given anew.
            // Without its line on the list nothing is deleted, and the next day tries again.
            if (Storage::disk('local')->put("gone/$this->shopId-".$shop->created_at?->getTimestamp(), '') !== true) {
                throw new RuntimeException('The list of deleted shops cannot be written.');
            }
            DB::afterCommit(fn () => Storage::disk('exports')->delete(array_map(fn ($name) => "$name.zip", $files)));
            foreach ($domains as $domain) {
                CloseOutside::soon($domain->outside_id, $domain->host);
            }
        }));
    }
}
