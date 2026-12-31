<?php

namespace App\Modules\Payments\Jobs;

use App\Modules\Payments\Actions\SettleTry;
use App\Modules\Payments\Contracts\PayDoor;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Payments\PayFailed;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Asks what became of a payment. Asking twice does no harm. */
final class AskTry implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 100;

    public int $uniqueFor = 300;

    public function __construct(public readonly int $shopId, public readonly int $id)
    {
        $this->onQueue('couriers');
    }

    public function uniqueId(): string
    {
        return (string) $this->id;
    }

    public function handle(Tenant $tenant, PayDoor $door, SettleTry $settle): void
    {
        $shop = Shop::query()->find($this->shopId);
        if ($shop !== null) {
            $tenant->run($shop, fn () => $this->ask($door, $settle));
        }
    }

    private function ask(PayDoor $door, SettleTry $settle): void
    {
        $try = PayTry::query()->with('account')->whereIn('state', ['paying', 'unsure', 'paid'])->find($this->id);
        if ($try === null || $try->payment_id === null) {
            return;
        }
        if ($try->state === 'paid') {
            $this->after($try, $door, $settle);

            return;
        }
        $keys = $try->words();
        if ($keys === null) {
            // Nobody can ask any more, so in the end a person has to look.
            $settle->trouble($try->id, new PayFailed('unsure'));

            return;
        }

        try {
            $told = $door->ask($keys, $try->payment_id);
        } catch (PayFailed $e) {
            // A question takes no money, so whatever went wrong says nothing about the payment.
            $settle->trouble($try->id, new PayFailed('unsure', $e->number));
            $try->turnedAway($e);

            return;
        }
        $settle->said($try->id, $told);
    }

    /** Paid already: perhaps the line on the order is missing, and what the company keeps is not known yet. */
    private function after(PayTry $try, PayDoor $door, SettleTry $settle): void
    {
        $try->placed_at !== null || $try->reason !== null ?: $settle->place($try->id);
        $try->refresh();
        $keys = $try->words();
        if ($try->fee !== null || $keys === null) {
            $try->update(['next_ask_at' => null]);

            return;
        }

        try {
            $told = $door->ask($keys, (string) $try->payment_id);
        } catch (PayFailed $e) {
            $try->turnedAway($e);
            $told = null;
        }
        // Without an answer the charge stays unknown. It is money of the shop's own books and stops nobody.
        $try->update([
            'fee' => $told?->fee, 'credited' => $told->credited ?? $try->credited, 'asked' => $try->asked + 1,
            'next_ask_at' => $told?->fee === null && $try->asked < 5 ? SettleTry::next(now(), $try->asked + 1) : null,
        ]);
    }
}
