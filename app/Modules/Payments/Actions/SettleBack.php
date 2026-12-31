<?php

namespace App\Modules\Payments\Actions;

use App\Modules\Orders\Actions\TakePayment;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderPayment;
use App\Modules\Orders\OrderRefused;
use App\Modules\Payments\Models\PayBack;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Payments\PayFailed;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** Writes down what became of money that went back. */
final class SettleBack
{
    /** Minutes until "they know nothing of it" means that it never went. */
    private const SURE_AFTER = 10;

    public function __construct(private readonly TakePayment $take) {}

    public function done(int $backId, string $trx): void
    {
        $this->open($backId, function (PayBack $back) use ($trx): bool {
            $back->update(['state' => 'done', 'trx_id' => $trx, 'done_at' => now(), 'reason' => null, 'next_ask_at' => now()->addMinute()]);

            return true;
        });
        $this->place($backId);
    }

    public function trouble(int $backId, PayFailed $e): void
    {
        $this->open($backId, function (PayBack $back) use ($e): bool {
            $back->state === 'asking' && $back->asked === 0 && $e->why !== 'unsure' ? $this->failed($back, $e->why) : $this->later($back);

            return false;
        });
    }

    /**
     * What they have sent back for this payment so far. The one that is not ours yet and has our amount is the one we look for.
     *
     * @param  array<string, array{int, bool}>  $all
     */
    public function said(int $backId, array $all): void
    {
        $back = PayBack::query()->findOrFail($backId);
        $known = PayBack::query()->where('try_id', $back->try_id)->whereNotNull('trx_id')->pluck('trx_id')->all();
        $other = array_filter($all, fn (string|int $trx) => ! in_array((string) $trx, $known, true), ARRAY_FILTER_USE_KEY);
        $new = array_keys(array_filter($other, fn (array $one) => $one[1] && $one[0] === $back->amount));
        if ($new !== []) {
            $this->done($backId, (string) $new[0]);

            return;
        }
        // Something of this payment is on its way. Called "not given", it would be sent a second time.
        $waits = array_any($other, fn (array $one) => ! $one[1]);
        $this->open($backId, function (PayBack $back) use ($waits): bool {
            ! $waits && $back->created_at->diffInMinutes(now()) >= self::SURE_AFTER ? $this->failed($back, 'refused') : $this->later($back);

            return false;
        });
    }

    /** The minus line on the order. Money that never had a place there needs none. */
    public function place(int $backId): void
    {
        DB::transaction(function () use ($backId): void {
            $try = PayTry::query()->findOrFail((int) PayBack::query()->whereKey($backId)->valueOrFail('try_id'));
            Order::withBinned()->lockForUpdate()->find($try->order_id);
            $back = PayBack::query()->lockForUpdate()->findOrFail($backId);
            if ($back->state !== 'done') {
                return;
            }
            if ($try->placed_at !== null && ! OrderPayment::query()->where('back_id', $back->id)->exists()) {
                try {
                    DB::transaction(fn () => ($this->take)((int) $try->order_id, -$back->amount, 'bkash', $back->trx_id, $back->once_key, backId: $back->id));
                } catch (OrderRefused $e) {
                    // Cannot be while a parcel waits for it. If it is, the money has gone and the order does not say so.
                    Log::error('Money went back and the order does not know', ['back' => $back->id, 'why' => $e->reason]);
                    $back->update(['reason' => 'no_place', 'next_ask_at' => null]);

                    return;
                }
            }
            $back->update(['next_ask_at' => null]);
        });
    }

    /** A person wants it asked once more. If this process dies, the clock asks. */
    public function again(int $backId): bool
    {
        return $this->open($backId, function (PayBack $back): bool {
            if ($back->state !== 'unsure' || $back->next_ask_at !== null) {
                return false;
            }
            $back->update(['next_ask_at' => now()->addMinutes(3)]);

            return true;
        }) === true;
    }

    public function never(int $backId): bool
    {
        return $this->open($backId, function (PayBack $back): bool {
            if ($back->state !== 'unsure' || $back->next_ask_at !== null) {
                return false;
            }
            $this->failed($back, 'person');

            return true;
        }) === true;
    }

    /** @param Closure(PayBack): bool $work */
    private function open(int $backId, Closure $work): ?bool
    {
        return DB::transaction(function () use ($backId, $work): ?bool {
            $back = PayBack::query()->lockForUpdate()->find($backId);

            return $back !== null && in_array($back->state, ['asking', 'unsure'], true) ? $work($back) : null;
        });
    }

    private function failed(PayBack $back, string $why): void
    {
        $back->update(['state' => 'failed', 'reason' => $why, 'next_ask_at' => null]);
    }

    private function later(PayBack $back): void
    {
        $next = SettleTry::next($back->created_at, $back->asked);
        $back->update(['state' => 'unsure', 'asked' => $back->asked + 1, 'next_ask_at' => $next, 'reason' => $next === null ? 'silent' : null]);
    }
}
