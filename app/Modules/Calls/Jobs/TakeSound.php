<?php

namespace App\Modules\Calls\Jobs;

use App\Modules\Calls\CallFailed;
use App\Modules\Calls\Contracts\PhoneCompany;
use App\Modules\Calls\Models\CallSound;
use App\Modules\Calls\SoundStore;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/** Gets a recording from the telephone company. */
final class TakeSound implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public readonly int $shopId, public readonly int $soundId) {}

    public function handle(Tenant $tenant, PhoneCompany $company): void
    {
        $shop = Shop::query()->find($this->shopId);
        $shop === null || $tenant->run($shop, function () use ($company): void {
            $sound = CallSound::query()->whereKey($this->soundId)->whereNotNull('next_ask_at')->first();
            if ($sound === null) {
                return;
            }
            try {
                $bytes = $company->sound($sound->ref);
                $name = $bytes === null ? null : SoundStore::name($bytes);
            } catch (CallFailed) {
                $bytes = $name = null;
            }
            if ($bytes === null || $name === null) {
                $gaveUp = $sound->tries + 1 >= CallSound::MOST_TRIES;
                $sound->update(['tries' => $sound->tries + 1] + ($gaveUp ? ['next_ask_at' => null] : []));
                $gaveUp && Log::warning('A recording did not come', ['sound' => $sound->id]);

                return;
            }
            $disk = Storage::disk(SoundStore::DISK);
            // From an attempt that broke off.
            $sound->name === null || $disk->delete($sound->name);
            // The name first. If we stop after that, the row still knows its file and takes it along when it goes.
            $sound->update(['name' => $name]);
            $disk->put($name, $bytes);
            // Deleted while we were at it: then nobody knows this file any more.
            CallSound::query()->whereKey($sound->id)->where('name', $name)->update(['next_ask_at' => null]) === 1 || $disk->delete($name);
        });
    }
}
