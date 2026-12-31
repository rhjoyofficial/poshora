<?php

namespace App\Modules\Leaving\Jobs;

use App\Modules\Leaving\Models\Export;
use App\Modules\Leaving\PackEverything;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

final class MakeExport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1000;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $shopId, public readonly int $exportId, public readonly string $language)
    {
        $this->onConnection('slow');
    }

    public function handle(Tenant $tenant, PackEverything $pack): void
    {
        $shop = Shop::query()->find($this->shopId);
        if ($shop === null) {
            return;
        }
        $before = app()->getLocale();
        app()->setLocale($this->language);
        try {
            $tenant->run($shop, function () use ($shop, $pack): void {
                if (Export::query()->whereKey($this->exportId)->where('state', 'waiting')->update(['state' => 'making']) !== 1) {
                    return;
                }
                $name = Str::lower(Str::random(40));
                $file = Storage::disk('exports')->path("$name.zip");
                File::ensureDirectoryExists(dirname($file));
                $left = $pack($shop, $file);
                Export::query()->whereKey($this->exportId)->update(['state' => 'ready', 'name' => $name, 'size' => File::size($file), 'left_out' => $left, 'ready_at' => now()]);
            });
        } finally {
            app()->setLocale($before);
        }
    }

    public function failed(?Throwable $e): void
    {
        $shop = Shop::query()->find($this->shopId);
        $shop === null ?: app(Tenant::class)->run($shop, fn () => Export::query()->whereKey($this->exportId)->whereIn('state', ['waiting', 'making'])->update(['state' => 'failed']));
    }
}
