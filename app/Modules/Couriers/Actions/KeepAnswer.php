<?php

namespace App\Modules\Couriers\Actions;

use App\Modules\Couriers\CourierFailed;
use App\Modules\Couriers\Enums\Phase;
use App\Modules\Couriers\Models\CourierAccount;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Couriers\ParcelRefused;
use App\Modules\Couriers\Said;
use App\Modules\Orders\Actions\History;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\OrderRefused;
use App\Modules\Payouts\Books;
use App\Modules\Payouts\Charges;
use App\Modules\Watching\Outside;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Writes down what a courier answered and lets the order follow it. */
final class KeepAnswer
{
    /** Minutes. So long after a call a parcel may still turn up in their books. */
    public const SURE_AFTER = 10;

    public function __construct(private readonly MoveOrder $move, private readonly Books $books, private readonly Charges $charges) {}

    /** @param Carbon $askedAt when the question was sent; an older answer never beats a newer one */
    public function said(int $parcelId, Said $said, Carbon $askedAt): void
    {
        $this->with($parcelId, function (Parcel $parcel, Order $order) use ($said, $askedAt): void {
            if ($parcel->said_at !== null && $parcel->said_at->greaterThan($askedAt)) {
                return;
            }

            Outside::worked((string) $parcel->getRawOriginal('courier'));
            $isNew = $parcel->state !== 'booked';
            // Whatever follows "partly delivered" is said of the rest. A person says what stayed.
            $phase = $parcel->state === 'booked' && $parcel->phase === Phase::Part ? Phase::Part : $said->phase;
            $before = [$parcel->phase, $parcel->reason];
            $parcel->fill([
                'state' => 'booked', 'outside_id' => $parcel->outside_id ?? $said->outsideId, 'code' => $parcel->code ?? $said->code,
                'charge' => $said->charge ?? $parcel->charge, 'said' => $said->word, 'phase' => $phase, 'said_at' => $askedAt,
                'reason' => null,
                // Spread out, so that a thousand parcels do not all ask in one minute.
                'next_ask_at' => $phase->isLast() ? null : now()->addMinutes(random_int(170, 190)),
            ]);
            if ($isNew) {
                History::add($order, 'booked', trim($parcel->courierLabel().' '.$parcel->code));
            }
            $parcel->reason = $this->follow($order, $parcel);
            if ($before !== [$parcel->phase, $parcel->reason]) {
                $parcel->looked_at = null;
            }
            $parcel->save();
            // Another charge than at the booking, after a payment has counted this parcel.
            if ($parcel->wasChanged('charge')) {
                $this->charges->write([$parcel->id]);
            }
        });
    }

    public function failed(int $parcelId, CourierFailed $e): void
    {
        $this->with($parcelId, function (Parcel $parcel, Order $order) use ($e): void {
            in_array($e->why, ['away', 'unsure'], true) ? Outside::failed((string) $parcel->getRawOriginal('courier')) : Outside::worked((string) $parcel->getRawOriginal('courier'));
            if ($e->why === 'keys') {
                // Not one more call with these keys: some couriers lock the door after ten.
                CourierAccount::query()->whereKey($parcel->account_id)->update(['state' => 'refused']);
            }
            if ($parcel->state === 'booked') {
                return;
            }
            if ($e->why === 'unsure') {
                $finds = $parcel->account?->courier->findsByRef() ?? false;
                $parcel->update(['state' => 'unsure', 'reason' => 'unsure', 'next_ask_at' => $finds ? now()->addMinutes(2) : null]);

                return;
            }
            // While we are not sure, "they do not answer" changes nothing.
            if ($parcel->state === 'unsure') {
                $parcel->update(['next_ask_at' => now()->addMinutes(10)]);

                return;
            }
            $this->end($parcel, $order, implode(',', [$e->why, ...$e->fields]));
        });
    }

    /** They do not know a parcel that we are not sure about. Right after a lost answer that can still change. */
    public function notKnown(int $parcelId): void
    {
        $this->with($parcelId, function (Parcel $parcel, Order $order): void {
            // Counted from the call and not from the tap: the queue can be far behind.
            $called = $parcel->called_at ?? $parcel->created_at;
            match (true) {
                $parcel->state === 'booked' => $parcel->update(['phase' => Phase::Unknown, 'reason' => 'not_known', ...($parcel->reason === 'not_known' ? [] : ['looked_at' => null])]),
                $called->diffInMinutes(now()) < self::SURE_AFTER => $parcel->update(['next_ask_at' => now()->addMinutes(3)]),
                // It was sent with other keys. That this account does not have it proves nothing, so a person looks.
                $parcel->sentWithOtherKeys() => $parcel->update(['next_ask_at' => null]),
                default => $this->end($parcel, $order, 'not_taken'),
            };
        });
    }

    /**
     * The seller looked in the courier's own panel: it is there, with this code.
     *
     * @throws ParcelRefused
     */
    public function settle(int $parcelId, string $code): void
    {
        $this->with($parcelId, function (Parcel $parcel, Order $order) use ($code): void {
            // A code that was typed wrong can be typed again, once the courier does not know it.
            if ($parcel->state !== 'unsure' && ($parcel->account === null || $parcel->state !== 'booked' || $parcel->phase !== Phase::Unknown)) {
                throw new ParcelRefused('step');
            }
            $same = Parcel::query()->whereKeyNot($parcel->id)->where('account_id', $parcel->account_id)->where(fn ($query) => $query->where('outside_id', $code)->orWhere('code', $code));
            if ($same->clone()->where('order_id', '<>', $order->id)->exists()) {
                throw new ParcelRefused('code_used');
            }
            // The same order had it before and somebody ended it by mistake: the number goes to this one.
            $number = $same->clone()->whereNotNull('outside_id')->latest('id')->value('outside_id');
            $same->whereNotNull('outside_id')->update(['outside_id' => null]);
            // People copy the code for the buyer, and that is not always the number the courier
            // answers to. Where our own name for the parcel works, we go on asking with that.
            $byRef = $parcel->account?->courier->findsByRef() === true && ! ctype_digit($code);
            $parcel->update(['state' => 'booked', 'outside_id' => $number ?? ($byRef ? null : $code), 'code' => $code, 'phase' => Phase::Waiting, 'reason' => null, 'looked_at' => null, 'next_ask_at' => now()]);
            History::add($order, 'booked', $parcel->courierLabel().' '.$code);
        });
    }

    /**
     * It never came to the courier, or it is over there. The order stays where it is.
     *
     * @param  bool  $theySaidSo  whether the courier told us, or only a person of the shop did
     *
     * @throws ParcelRefused
     */
    public function gone(int $parcelId, bool $theySaidSo = false): void
    {
        $this->with($parcelId, function (Parcel $parcel, Order $order) use ($theySaidSo): void {
            if ($parcel->state === 'unsure') {
                // Asked with other keys than it was sent with, their "no" is about another account.
                $theySaidSo = $theySaidSo && ! $parcel->sentWithOtherKeys();
                $this->end($parcel, $order, $theySaidSo ? 'not_taken' : 'looked_not_there');

                return;
            }
            if (! $parcel->mayEnd()) {
                throw new ParcelRefused('step');
            }
            if ($this->books->needs($parcel->id)) {
                throw new ParcelRefused('counted');
            }
            // Whoever books this order next is told.
            $parcel->update(['state' => 'cancelled', 'reason' => 'ended', 'next_ask_at' => null]);
            History::add($order, 'parcel_over', trim($parcel->courierLabel().' '.$parcel->code));
        });
    }

    /**
     * @return bool false if the courier has said meanwhile that it is on its way
     *
     * @throws ParcelRefused
     */
    public function letGo(int $parcelId): bool
    {
        $gone = true;
        $counted = false;
        $this->with($parcelId, function (Parcel $parcel, Order $order) use (&$gone, &$counted): void {
            // Asked again under the lock: a payment can have been closed while the courier was answering.
            if ($this->books->needs($parcel->id)) {
                $counted = true;
                // They may have taken it off already. Their next answer says so.
                $parcel->account_id !== null && $parcel->update(['next_ask_at' => now()]);

                return;
            }
            if ($parcel->account_id !== null && $parcel->phase !== Phase::Waiting) {
                $gone = false;
                $parcel->update(['next_ask_at' => now()]);

                return;
            }
            $parcel->update(['state' => 'cancelled', 'next_ask_at' => null]);
            History::add($order, 'parcel_off', trim($parcel->courierLabel().' '.$parcel->code));
        });
        if ($counted) {
            throw new ParcelRefused('counted');
        }

        return $gone;
    }

    private function end(Parcel $parcel, Order $order, string $reason): void
    {
        $parcel->update(['state' => 'refused', 'reason' => mb_substr($reason, 0, 80), 'next_ask_at' => null]);
        History::add($order, 'not_booked', $parcel->courierLabel());
    }

    /** The order first and the parcel second, always, so two workers cannot block each other. */
    private function with(int $parcelId, Closure $work): void
    {
        DB::transaction(function () use ($parcelId, $work): void {
            $orderId = Parcel::query()->whereKey($parcelId)->value('order_id');
            $order = Order::query()->lockForUpdate()->find($orderId);
            $parcel = Parcel::query()->with('account')->alive()->lockForUpdate()->find($parcelId);

            if ($order !== null && $parcel !== null) {
                $work($parcel, $order);
            }
        }, 3);
    }

    /** @return string|null why the order could not follow */
    private function follow(Order $order, Parcel $parcel): ?string
    {
        $note = trim($parcel->courierLabel().' '.$parcel->code);
        $here = $order->state;

        $road = match ($parcel->phase) {
            Phase::Moving, Phase::Handed, Phase::Part, Phase::Lost => [OrderState::Packed, OrderState::Sent],
            Phase::Delivered => [OrderState::Packed, OrderState::Sent, OrderState::Delivered],
            Phase::Back => $here === OrderState::Sent ? [OrderState::Returned] : [],
            default => [],
        };
        // It never left the shop, so nothing has to come back.
        if ($parcel->phase === Phase::Back && in_array($here, [OrderState::Confirmed, OrderState::Packed], true)) {
            $parcel->state = 'cancelled';

            return null;
        }
        // A step that somebody took by hand is shown beside the courier's word, not undone.
        if ($parcel->phase === Phase::Delivered && in_array($here, [OrderState::Returned, OrderState::Cancelled], true)
            || $parcel->phase === Phase::Back && $here === OrderState::Delivered) {
            return 'disagrees';
        }

        $start = array_search($here, [OrderState::Confirmed, ...$road], true);
        if ($start === false && $parcel->phase !== Phase::Back) {
            return null;
        }
        foreach ($parcel->phase === Phase::Back ? $road : array_slice($road, (int) $start) as $to) {
            try {
                $order = ($this->move)($order->id, $to, $order->version, true, $note);
            } catch (OrderRefused) {
                return 'order_stuck';
            }
        }

        return null;
    }
}
