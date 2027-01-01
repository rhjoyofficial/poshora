<?php

namespace App\Modules\Payments\Actions;

use App\Modules\Orders\Actions\TakePayment;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\OrderRefused;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Payments\PayFailed;
use App\Modules\Payments\Told;
use App\Support\Audit\AuditLog;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Writes down what became of a try. "Paid" and "not paid" are said only when it is sure. */
final class SettleTry
{
    /** Minutes between two questions. After a day a person decides. */
    public const WAITS = [1, 2, 5, 10, 30];

    /** So long "not yet" may only mean that they are still at it. */
    private const SURE_AFTER = 2;

    public function __construct(private readonly TakePayment $take, private readonly AuditLog $audit) {}

    public function said(int $tryId, ?Told $told): void
    {
        try {
            if ($told?->paid === true && $this->late($tryId, $told)) {
                $this->place($tryId);

                return;
            }
            $paid = $this->open($tryId, fn (PayTry $try): bool => match (true) {
                $told === null || ! $told->paid => $this->notPaid($try),
                $told->invoice !== $try->invoice, $told->amount !== $try->amount, $told->currency !== 'BDT' => $this->differs($try),
                default => $this->paid($try, $told),
            });
        } catch (QueryException $e) {
            // Their number stands at another payment already.
            if ($e->getCode() !== '23505') {
                throw $e;
            }
            $paid = $this->open($tryId, $this->differs(...));
        }

        if ($paid === true) {
            $this->place($tryId);
        }
    }

    public function trouble(int $tryId, PayFailed $e): void
    {
        $this->open($tryId, function (PayTry $try) use ($e): bool {
            // Before anybody was asked for the money these four mean that none moved. Later they say nothing about it.
            $first = $try->state === 'paying' && $try->asked === 0;
            $first && $e->why !== 'unsure' ? $this->failed($try, $e->why) : $this->later($try);

            return false;
        });
        $e->why !== 'keys' ?: PayTry::query()->with('account')->find($tryId)?->turnedAway($e);
    }

    /** Writes the money on the order. If the order takes none any more it stays without a place, and a person decides. */
    public function place(int $tryId): void
    {
        DB::transaction(function () use ($tryId): void {
            $orderId = PayTry::query()->whereKey($tryId)->valueOrFail('order_id');
            if ($orderId === null) {
                // A bill of ours. The database writes the bill and the paid days.
                DB::select('select settle_bill(?)', [$tryId]);

                return;
            }
            Order::withBinned()->lockForUpdate()->find($orderId);
            $try = PayTry::query()->lockForUpdate()->findOrFail($tryId);
            if ($try->state !== 'paid' || $try->placed_at !== null || $try->settled_at !== null) {
                return;
            }
            // All of it or nothing: with a part gone the order would show money that nobody has.
            if ($try->backs()->where('state', '<>', 'failed')->exists()) {
                return;
            }
            try {
                // A step of its own, so that a "no" of the database does not undo the rest.
                DB::transaction(fn () => ($this->take)((int) $try->order_id, $try->amount, 'bkash', $try->trx_id, $try->once_key, tryId: $try->id));
                $try->update(['placed_at' => now(), 'reason' => null]);
            } catch (OrderRefused $e) {
                // An order that is full already may be full because of this very money.
                $counted = $e->reason === 'used' || DB::scalar('select try_is_counted(?)', [$try->id]) === true;
                $try->update(['reason' => $counted ? 'counted' : 'no_place']);
            }
        });
    }

    /** A person wants it asked once more. If this process dies, the clock asks. */
    public function again(int $tryId): bool
    {
        return $this->open($tryId, function (PayTry $try): bool {
            if ($try->state !== 'unsure' || $try->next_ask_at !== null) {
                return false;
            }
            $try->update(['next_ask_at' => now()->addMinutes(3)]);

            return true;
        }) === true;
    }

    /** A person has looked in the account of the shop and the money is not there. */
    public function never(int $tryId): bool
    {
        return $this->open($tryId, function (PayTry $try): bool {
            if ($try->state !== 'unsure' || $try->next_ask_at !== null) {
                return false;
            }
            $this->failed($try, 'person');

            return true;
        }) === true;
    }

    /**
     * The owner has given it back in another way, or agreed something else. bKash has its limits: 60 days,
     * and not always all of it. Without this such money would keep every parcel of the order waiting.
     */
    public function settled(int $tryId): bool
    {
        return DB::transaction(function () use ($tryId): bool {
            $try = PayTry::query()->lockForUpdate()->findOrFail($tryId);
            if ($try->order_id === null || PayTry::withoutPlace()->whereKey($try->id)->doesntExist() || $try->backs()->whereIn('state', ['asking', 'unsure'])->exists()) {
                return false;
            }
            $try->update(['settled_at' => now(), 'reason' => 'outside']);
            $this->audit->write('pay.settled', $try->order()->withoutGlobalScope('bin')->first(), null, ['amount' => $try->amount - (int) $try->backs()->where('state', 'done')->sum('amount'), 'trx' => $try->trx_id]);

            return true;
        });
    }

    /** Written down as not paid, and now they say that it was. The money is there, so it cannot stay a "no". */
    private function late(int $tryId, Told $told): bool
    {
        return DB::transaction(function () use ($tryId, $told): bool {
            $try = PayTry::query()->lockForUpdate()->find($tryId);
            if ($try === null || $try->state !== 'failed' || $try->tried_at === null) {
                return false;
            }
            $fits = $told->invoice === $try->invoice && $told->amount === $try->amount && $told->currency === 'BDT';
            Log::error('A payment came after it was written down as not paid', ['try' => $try->id, 'fits' => $fits]);

            return $fits && $this->paid($try, $told);
        });
    }

    /**
     * @param  Closure(PayTry): bool  $work
     * @return bool|null null when it had an end already
     */
    private function open(int $tryId, Closure $work): ?bool
    {
        return DB::transaction(function () use ($tryId, $work): ?bool {
            $try = PayTry::query()->lockForUpdate()->find($tryId);

            return $try !== null && in_array($try->state, ['paying', 'unsure'], true) ? $work($try) : null;
        });
    }

    private function paid(PayTry $try, Told $told): bool
    {
        $try->update([
            'state' => 'paid', 'trx_id' => $told->trx, 'paid_at' => now(), 'credited' => $told->credited, 'fee' => $told->fee,
            'may_go_back' => $told->mayGoBack === null ? null : min($told->mayGoBack, $try->amount), 'reason' => null,
            // What they keep is told only when asked, so one question follows. It also finds a line that was not written on the order.
            'asked' => 0, 'next_ask_at' => now()->addMinute(),
        ]);

        return true;
    }

    private function notPaid(PayTry $try): bool
    {
        $try->tried_at !== null && $try->tried_at->diffInMinutes(now()) >= self::SURE_AFTER ? $this->failed($try, 'refused') : $this->later($try);

        return false;
    }

    /** Somebody paid something, but not this. No machine may decide what it is. */
    private function differs(PayTry $try): bool
    {
        Log::error('A payment does not fit', ['try' => $try->id]);
        $try->update(['state' => 'unsure', 'reason' => 'differs', 'next_ask_at' => null]);

        return false;
    }

    private function failed(PayTry $try, string $why): void
    {
        $try->update(['state' => 'failed', 'reason' => $why, 'next_ask_at' => null]);
    }

    private function later(PayTry $try): void
    {
        $next = self::next($try->tried_at ?? $try->created_at, $try->asked);
        $try->update(['state' => 'unsure', 'asked' => $try->asked + 1, 'next_ask_at' => $next, 'reason' => $next === null ? 'silent' : null]);
    }

    public static function next(Carbon $since, int $asked): ?Carbon
    {
        return $since->lt(now()->subDay()) ? null : now()->addMinutes(self::WAITS[min($asked, count(self::WAITS) - 1)]);
    }
}
