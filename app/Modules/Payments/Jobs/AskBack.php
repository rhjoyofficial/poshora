<?php

namespace App\Modules\Payments\Jobs;

use App\Modules\Payments\Actions\SettleBack;
use App\Modules\Payments\Contracts\PayDoor;
use App\Modules\Payments\Models\PayBack;
use App\Modules\Payments\PayFailed;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Asks what became of money that was sent back. Asking twice does no harm. */
final class AskBack implements ShouldBeUniqueUntilProcessing, ShouldQueue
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

    public function handle(Tenant $tenant, PayDoor $door, SettleBack $settle): void
    {
        $shop = Shop::query()->find($this->shopId);
        if ($shop !== null) {
            $tenant->run($shop, fn () => $this->ask($door, $settle));
        }
    }

    private function ask(PayDoor $door, SettleBack $settle): void
    {
        $back = PayBack::query()->with('try.account')->whereIn('state', ['asking', 'unsure', 'done'])->find($this->id);
        if ($back === null) {
            return;
        }
        if ($back->state === 'done') {
            $settle->place($back->id);

            return;
        }
        $try = $back->try;
        $keys = $try->words();
        if ($keys === null) {
            // Nobody can ask any more, so in the end a person has to look.
            $settle->trouble($back->id, new PayFailed('unsure'));

            return;
        }

        try {
            $all = $door->gaveBack($keys, (string) $try->payment_id, (string) $try->trx_id);
        } catch (PayFailed $e) {
            $settle->trouble($back->id, new PayFailed('unsure', $e->number));
            $try->turnedAway($e);

            return;
        }
        $settle->said($back->id, $all);
    }
}
