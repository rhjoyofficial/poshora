<?php

namespace App\Modules\Names\Jobs;

use App\Modules\Messages\OwnerSms;
use App\Modules\Names\Contracts\NameSeller;
use App\Modules\Names\Models\BoughtName;
use App\Modules\Names\NameFailed;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/** A name ends soon, or has ended. Nothing is renewed by itself, so the owner has to hear of it in time. */
final class TellOfName implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Nothing to tell. The code for moving was shown, so we look whether the name has left. */
    private const LOOK = 99;

    public function __construct(public readonly int $shopId, public readonly int $nameId, public readonly int $step)
    {
        $this->onQueue('messages');
    }

    public function handle(Tenant $tenant, NameSeller $seller, OwnerSms $owner): void
    {
        $shop = Shop::query()->find($this->shopId);
        if ($shop === null) {
            return;
        }
        $fill = $tenant->run($shop, function () use ($seller): ?array {
            $name = BoughtName::query()->find($this->nameId);
            if ($name === null || $name->state !== 'ours' || $name->renew_bill_id !== null || ($this->step !== self::LOOK && $name->told !== null && $name->told <= $this->step)) {
                return null;
            }
            try {
                // Moved to another company. Then its end is no matter of ours.
                if ($seller->held($name->name) === null) {
                    DB::select('select name_gone(?)', [$name->id]);

                    return null;
                }
            } catch (NameFailed) {
                // They do not answer. One word too many is better than a name that is lost.
            }
            if ($this->step === self::LOOK) {
                return null;
            }
            $name->update(['told' => $this->step]);

            return ['name' => $name->name, 'day' => $name->until_day?->format('j/n/Y') ?? '', 'last' => $name->until_day?->copy()->addDays(BoughtName::RENEW_AFTER)->format('j/n/Y') ?? ''];
        });
        $fill === null ?: $owner->send($shop, $this->step === 0 ? 'name_ended' : 'name_ending', $fill);
    }
}
