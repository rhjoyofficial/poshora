<?php

namespace App\Modules\Couriers\Jobs;

use App\Modules\Couriers\Actions\KeepAnswer;
use App\Modules\Couriers\CourierDesk;
use App\Modules\Couriers\CourierFailed;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Asks a courier where one parcel is. Asking twice does no harm. */
final class AskParcel implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    /** One question about a parcel waits in the queue, not ten. A lost job blocks no longer than this. */
    public int $uniqueFor = 300;

    public function __construct(public readonly int $shopId, public readonly int $parcelId)
    {
        $this->onQueue('couriers');
    }

    public function uniqueId(): string
    {
        return (string) $this->parcelId;
    }

    public function handle(Tenant $tenant, CourierDesk $desk, KeepAnswer $keep): void
    {
        $shop = Shop::query()->find($this->shopId);

        if ($shop !== null) {
            $tenant->run($shop, fn () => $this->ask($desk, $keep));
        }
    }

    private function ask(CourierDesk $desk, KeepAnswer $keep): void
    {
        $parcel = Parcel::query()->alive()->with(['account', 'order'])->find($this->parcelId);
        if ($parcel === null || $parcel->account === null || $parcel->account->state !== 'ready') {
            return;
        }

        if ($parcel->state === 'booking') {
            $since = $parcel->called_at ?? $parcel->created_at;
            if ($since->diffInMinutes(now()) < 9) {
                $parcel->update(['next_ask_at' => $since->addMinutes(10)]);

                return;
            }
            // The worker never came back. If it had not called yet, it never will now.
            $neverSent = Parcel::query()->whereKey($parcel->id)->where('state', 'booking')->where('asked', 0)->update(['asked' => 1]) === 1;
            $keep->failed($parcel->id, new CourierFailed($neverSent ? 'away' : 'unsure'));

            return;
        }
        if ($parcel->state === 'unsure' && ! $parcel->account->courier->findsByRef()) {
            return;
        }

        $askedAt = now();
        try {
            $said = $desk->for($parcel->account->courier)->ask($parcel->account, $parcel);
            $said === null ? $keep->notKnown($parcel->id) : $keep->said($parcel->id, $said, $askedAt);
        } catch (CourierFailed $e) {
            $keep->failed($parcel->id, $desk->why($parcel->account, $e));
        } catch (Throwable $e) {
            Log::error('A parcel could not be asked about', ['parcel' => $parcel->id, 'fault' => $e::class, 'at' => basename($e->getFile()).':'.$e->getLine()]);
        }
    }
}
