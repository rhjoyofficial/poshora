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
use Throwable;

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
            // Counted before we ask. So it ends, also when we are stopped in the middle.
            $last = $sound->tries + 1 >= CallSound::MOST_TRIES;
            $sound->tries >= CallSound::MOST_TRIES || $sound->update(['tries' => $sound->tries + 1]);
            try {
                $came = $this->take($sound, $company);
            } catch (Throwable $e) {
                $e instanceof CallFailed || report($e);
                $came = false;
            }
            if (! $came && $last) {
                // A half of it is not a recording.
                $sound->name === null || Storage::disk(SoundStore::DISK)->delete($sound->name);
                $sound->update(['name' => null, 'next_ask_at' => null]);
                Log::warning('A recording did not come', ['sound' => $sound->id]);
            }
        });
    }

    /** @throws CallFailed */
    private function take(CallSound $sound, PhoneCompany $company): bool
    {
        $bytes = $company->sound($sound->ref);
        $name = $bytes === null ? null : SoundStore::name($bytes);
        if ($bytes === null || $name === null) {
            return false;
        }
        $disk = Storage::disk(SoundStore::DISK);
        // From an attempt that broke off.
        $sound->name === null || $disk->delete($sound->name);
        // The name first. If we stop after that, the row still knows its file and takes it along when it goes.
        $sound->update(['name' => $name]);
        if (! $disk->put($name, $bytes)) {
            return false;
        }
        // Deleted while we were at it: then nobody knows this file any more.
        CallSound::query()->whereKey($sound->id)->where('name', $name)->update(['next_ask_at' => null]) === 1 || $disk->delete($name);

        return true;
    }
}
