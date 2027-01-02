<?php

namespace App\Modules\Import\Jobs;

use App\Modules\Import\Actions\BringRow;
use App\Modules\Import\Models\Import;
use App\Modules\Import\Models\ImportRow;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Makes products of the rows that are settled, one after the other. */
final class BringRows implements ShouldQueue
{
    use Queueable;

    private const SECONDS = 840;

    public int $tries = 1;

    public int $timeout = 1000;

    public function __construct(public readonly int $shopId, public readonly int $importId, public readonly int $memberId)
    {
        $this->onConnection('slow');
    }

    public function handle(Tenant $tenant, BringRow $bring): void
    {
        $shop = Shop::query()->find($this->shopId);
        if ($shop === null) {
            return;
        }

        $seat = $tenant->run($shop, fn () => Member::query()->with('adjustments')->find($this->memberId));
        // Somebody who lost the right meanwhile does not go on by a worker.
        if ($seat === null || ! $seat->may(Permission::Products)) {
            $tenant->run($shop, fn () => Import::query()->find($this->importId)?->go('bringing', 'ready', 'stopped'));

            return;
        }

        $tenant->runFor($shop, $seat, function () use ($bring, $seat): void {
            $import = Import::query()->where('state', 'bringing')->find($this->importId);
            $end = microtime(true) + self::SECONDS;
            if ($import === null || ! $import->takeTurn('bringing')) {
                return;
            }
            while ($import->beat('bringing')) {
                $row = ImportRow::query()->where('import_id', $import->id)->where('state', 'waiting')->where('skip', false)->whereNull('ask')->orderBy('id')->first();
                if ($row === null) {
                    $left = $import->rows()->where('state', '<>', 'here')->where('skip', false)->exists();
                    $import->go('bringing', $left ? 'ready' : 'done');

                    return;
                }
                if (microtime(true) > $end) {
                    $import->waitAgain('bringing');
                    self::dispatch($this->shopId, $this->importId, $this->memberId);

                    return;
                }
                if (! $bring($import, $row->id, $seat)) {
                    // Others may import meanwhile, and the photos are not fetched again and again.
                    $import->waitAgain('bringing');
                    self::dispatch($this->shopId, $this->importId, $this->memberId)->delay(60);

                    return;
                }
            }
        });
    }
}
