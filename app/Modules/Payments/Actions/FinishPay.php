<?php

namespace App\Modules\Payments\Actions;

use App\Modules\Payments\Contracts\PayDoor;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Payments\PayFailed;
use Illuminate\Support\Facades\DB;
use Throwable;

/** The buyer came back. What the address says is no proof, so the company is asked to take the money now. */
final class FinishPay
{
    public function __construct(private readonly PayDoor $door, private readonly SettleTry $settle) {}

    public function __invoke(PayTry $try, bool $agreed): PayTry
    {
        if (! $agreed) {
            // Nothing is closed by it: anybody can type this address, and the buyer may still go back and pay.
            PayTry::query()->whereKey($try->id)->where('state', 'made')->update(['reason' => 'left']);

            return $try->refresh();
        }
        if (! $this->claim($try)) {
            return $try->refresh();
        }

        try {
            $told = $this->door->finish($try->words() ?? throw new PayFailed('keys'), (string) $try->payment_id);
        } catch (PayFailed $e) {
            $this->settle->trouble($try->id, $e);

            return $try->refresh();
        } catch (Throwable $e) {
            // A fault of ours in the middle of it. Money may have moved, so somebody has to ask.
            $this->settle->trouble($try->id, new PayFailed('unsure'));
            report($e);

            return $try->refresh();
        }
        $this->settle->said($try->id, $told);

        return $try->refresh();
    }

    /** Two tabs, a reload and the clock: only one of them ever takes the money. */
    private function claim(PayTry $try): bool
    {
        return DB::transaction(function () use ($try): bool {
            $not = $try->paidFor()->not($try->amount);
            $now = PayTry::query()->lockForUpdate()->findOrFail($try->id);
            if ($now->state !== 'made' || $now->payment_id === null) {
                return false;
            }
            // Things changed while the buyer was away. The money is not taken at all then.
            $not = match (true) {
                $now->created_at->lt(now()->subHours(23)) => 'late',
                // The shop has taken this account off since, or put another one in its place.
                $now->account_id !== null && $now->account?->old_at !== null => 'changed',
                default => $not,
            };
            if ($not !== null) {
                $now->update(['state' => 'failed', 'reason' => $not]);

                return false;
            }
            // If this process dies, the clock asks what became of it.
            $now->update(['state' => 'paying', 'reason' => null, 'tried_at' => now(), 'next_ask_at' => now()->addMinutes(3)]);

            return true;
        });
    }
}
