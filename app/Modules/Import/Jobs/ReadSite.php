<?php

namespace App\Modules\Import\Jobs;

use App\Modules\Import\Actions\KeepRows;
use App\Modules\Import\Found;
use App\Modules\Import\Models\Import;
use App\Modules\Import\Source;
use App\Modules\Import\Sources\ProductPages;
use App\Modules\Import\Sources\Shopify;
use App\Modules\Import\Sources\Woo;
use App\Modules\Shops\Models\Shop;
use App\Support\SiteFailed;
use App\Support\StrangerSite;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Reads the products of a site into the list. Nothing becomes a product here. */
final class ReadSite implements ShouldQueue
{
    use Queueable;

    private const SECONDS = 840;

    public int $tries = 1;

    public int $timeout = 1000;

    public function __construct(public readonly int $shopId, public readonly int $importId)
    {
        $this->onConnection('slow');
    }

    public function handle(Tenant $tenant, StrangerSite $site, KeepRows $keep): void
    {
        $shop = Shop::query()->find($this->shopId);
        if ($shop !== null) {
            $tenant->run($shop, fn () => $this->read($site, $keep));
        }
    }

    private function read(StrangerSite $site, KeepRows $keep): void
    {
        $import = Import::query()->where('state', 'reading')->find($this->importId);
        if ($import === null || ! $import->takeTurn('reading')) {
            return;
        }

        $end = microtime(true) + self::SECONDS;
        $site->until($end);
        $why = 'nothing';
        try {
            foreach ([new Shopify, new Woo, new ProductPages] as $source) {
                $all = $this->from($source, $site, $import->place, $why);
                if ($all !== null) {
                    $why = $keep($import, $all, fn (): bool => microtime(true) < $end && $import->beat('reading'));
                    break;
                }
            }
        } catch (SiteFailed $e) {
            $why = $e->why;
        } catch (Throwable $e) {
            // No text of the error: a stranger's page may be in it.
            Log::error('A site could not be read to the end', ['import' => $import->id, 'fault' => $e::class, 'at' => basename($e->getFile()).':'.$e->getLine()]);
            $why = 'fault';
        }

        $some = $import->rows()->exists();
        $import->go('reading', $some ? 'ready' : 'failed', $some ? $why : $why ?? 'nothing');
    }

    /** @return iterable<Found|null>|null */
    private function from(Source $source, StrangerSite $site, string $place, ?string &$why): ?iterable
    {
        try {
            return $source->read($site, $place);
        } catch (SiteFailed $e) {
            // A wrong address stays wrong. A silent page may only mean that this way is closed.
            if (in_array($e->why, ['address', 'unknown', 'time'], true)) {
                throw $e;
            }
            $why = $e->why;

            return null;
        }
    }
}
