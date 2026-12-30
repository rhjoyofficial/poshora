<?php

namespace App\Modules\Couriers\Jobs;

use App\Modules\Couriers\Actions\KeepAnswer;
use App\Modules\Couriers\Booking;
use App\Modules\Couriers\CourierDesk;
use App\Modules\Couriers\CourierFailed;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Orders\Models\OrderLine;
use App\Modules\Shops\Models\Shop;
use App\Support\Phone;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Gives one parcel to its courier. It can run once in its life, whatever the queue does. */
final class SendParcel implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public readonly int $shopId, public readonly int $parcelId)
    {
        $this->onQueue('couriers');
    }

    public function handle(Tenant $tenant, CourierDesk $desk, KeepAnswer $keep): void
    {
        $shop = Shop::query()->find($this->shopId);

        if ($shop !== null) {
            $tenant->run($shop, fn () => $this->send($desk, $keep));
        }
    }

    private function send(CourierDesk $desk, KeepAnswer $keep): void
    {
        // Whoever turns 0 into 1 may call. A second worker, or the same job given out again, may not.
        $mine = Parcel::query()->whereKey($this->parcelId)->where('state', 'booking')->where('asked', 0)
            ->update(['asked' => 1, 'called_at' => now(), 'next_ask_at' => now()->addMinutes(10)]) === 1;
        $parcel = $mine ? Parcel::query()->with(['order.lines', 'account'])->find($this->parcelId) : null;

        if ($parcel === null || $parcel->account === null) {
            return;
        }
        $askedAt = now();

        try {
            // The keys may have been refused by the parcel before this one.
            if ($parcel->account->state !== 'ready') {
                throw new CourierFailed('keys');
            }
            $keep->said($parcel->id, $desk->for($parcel->account->courier)->book($parcel->account, self::booking($parcel)), $askedAt);
        } catch (CourierFailed $e) {
            $keep->failed($parcel->id, $desk->why($parcel->account, $e));
        } catch (Throwable $e) {
            // Our own fault, maybe after the courier took it. No text of the error: it can hold the buyer's data.
            Log::error('A parcel could not be finished', ['parcel' => $parcel->id, 'fault' => $e::class, 'at' => basename($e->getFile()).':'.$e->getLine()]);
            $keep->failed($parcel->id, new CourierFailed('unsure'));
        }
    }

    private static function booking(Parcel $parcel): Booking
    {
        $order = $parcel->order;

        return new Booking(
            ref: $parcel->ref, name: mb_substr($order->name, 0, 100), phone: Phone::local($order->phone),
            address: $order->address, collect: $parcel->collect, weight: $parcel->weight,
            pieces: (int) $order->lines->sum('quantity'), worth: $order->subtotal,
            goods: mb_substr($order->lines->map(fn (OrderLine $line) => trim("$line->name $line->label")." x$line->quantity")->join(', '), 0, 200),
            note: $parcel->note, areaId: $parcel->area_id, areaName: $parcel->area_name,
            phone2: $order->phone2 === null ? null : Phone::local($order->phone2),
        );
    }
}
