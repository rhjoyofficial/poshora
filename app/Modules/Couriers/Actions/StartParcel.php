<?php

namespace App\Modules\Couriers\Actions;

use App\Modules\Couriers\Jobs\SendParcel;
use App\Modules\Couriers\Models\CourierAccount;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Couriers\ParcelRefused;
use App\Modules\Orders\Actions\History;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\PayBack;
use App\Modules\Payments\Models\PayClaim;
use App\Modules\Payments\Models\PayTry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Writes the parcel down first and calls the courier afterwards. Whatever happens to
 * the call, there is a line that says a parcel may be out there.
 */
final class StartParcel
{
    /**
     * @param  int  $seen  the version of the order the person had on the page
     * @param  array{id: string, name: string}|null  $area
     *
     * @throws ParcelRefused
     */
    public function __invoke(int $orderId, int $seen, CourierAccount $account, int $weight = 500, ?string $note = null, ?array $area = null): Parcel
    {
        if ($account->state !== 'ready') {
            throw new ParcelRefused('keys');
        }
        if ($account->courier->needsPlace() && $account->place === null) {
            throw new ParcelRefused('place');
        }

        return DB::transaction(function () use ($orderId, $seen, $account, $weight, $note, $area): Parcel {
            $order = $this->order($orderId, $seen, [OrderState::Confirmed, OrderState::Packed]);
            $this->moneyIsStill($order);
            // A rider collects whole taka. The rest would be missing in every payout.
            if ($order->toCollect() % 100 !== 0) {
                throw new ParcelRefused('poisha');
            }

            $parcel = Parcel::query()->create([
                'order_id' => $order->id, 'account_id' => $account->id, 'courier' => $account->courier->value,
                'ref' => $order->number.'-'.Str::lower(Str::random(6)), 'weight' => $weight, 'note' => $note,
                'area_id' => $area['id'] ?? null, 'area_name' => $area['name'] ?? null,
                // If the worker dies, the clock finds this line.
                'next_ask_at' => now()->addMinutes(10),
            ])->refresh();
            SendParcel::dispatch($parcel->shop_id, $parcel->id)->afterCommit();

            return $parcel;
        });
    }

    /**
     * The seller gave it to a courier without us and has a code.
     *
     * @throws ParcelRefused
     */
    public function byHand(int $orderId, int $seen, string $courier, string $code): Parcel
    {
        return DB::transaction(function () use ($orderId, $seen, $courier, $code): Parcel {
            $order = $this->order($orderId, $seen, [OrderState::Confirmed, OrderState::Packed, OrderState::Sent]);
            // With one that has left already only its code is written down.
            if ($order->state !== OrderState::Sent) {
                $this->moneyIsStill($order);
            }
            $parcel = Parcel::query()->create([
                'order_id' => $order->id, 'courier' => $courier, 'code' => $code, 'state' => 'booked', 'phase' => 'moving',
                'ref' => $order->number.'-'.Str::lower(Str::random(6)),
            ])->refresh();
            History::add($order, 'booked', "$courier $code");

            return $parcel;
        });
    }

    /** What the rider collects depends on whether that money really came, or really went. */
    private function moneyIsStill(Order $order): void
    {
        if (PayBack::query()->whereIn('state', ['asking', 'unsure'])->whereHas('try', fn ($try) => $try->where('order_id', $order->id)->whereNotNull('placed_at'))->exists()) {
            throw new ParcelRefused('going_back');
        }
        if (PayTry::query()->where('order_id', $order->id)->where(fn ($some) => $some->whereIn('state', ['paying', 'unsure'])->orWhereIn('id', PayTry::withoutPlace()->select('id')))->exists()
            || PayClaim::waiting()->where('order_id', $order->id)->exists()) {
            throw new ParcelRefused('paying');
        }
    }

    /** @param list<OrderState> $from */
    private function order(int $id, int $seen, array $from): Order
    {
        $order = Order::query()->lockForUpdate()->findOrFail($id);

        if (! in_array($order->state, $from, true)) {
            throw new ParcelRefused('step');
        }
        if ($order->version !== $seen) {
            throw new ParcelRefused('old_page');
        }
        if (Parcel::query()->alive()->where('order_id', $id)->exists()) {
            throw new ParcelRefused('has_one');
        }

        return $order;
    }
}
