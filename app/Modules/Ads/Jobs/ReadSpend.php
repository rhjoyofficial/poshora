<?php

namespace App\Modules\Ads\Jobs;

use App\Modules\Ads\Actions\KeepSpend;
use App\Modules\Ads\AdFailed;
use App\Modules\Ads\Models\SpendAccount;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

/** Reads what the ads of one shop cost. The database hands each account out once (spend_due). */
final class ReadSpend implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public readonly int $shopId, public readonly int $accountId)
    {
        $this->onQueue('default');
    }

    public function handle(Tenant $tenant, KeepSpend $keep): void
    {
        $shop = Shop::query()->find($this->shopId);

        if ($shop !== null && $shop->status !== 'closed') {
            $tenant->run($shop, fn () => $this->read($keep));
        }
    }

    private function read(KeepSpend $keep): void
    {
        $account = SpendAccount::query()->find($this->accountId);
        if ($account === null) {
            return;
        }
        // Another key was typed while they were answering: then this answer says nothing about it.
        $same = SpendAccount::query()->whereKey($account->id)->where('updated_at', $account->getRawOriginal('updated_at'));

        try {
            $keep->read($account);
        } catch (AdFailed $e) {
            $same->update($e->why === 'away' ? ['next_at' => now()->addMinutes(20)] : ['state' => $e->why === 'money' ? 'money' : 'refused']);

            return;
        } catch (Throwable $e) {
            // No text of the error: it can hold the key.
            Log::error('What ads cost was not read', ['account' => $account->id, 'fault' => $e::class, 'at' => basename($e->getFile()).':'.$e->getLine()]);

            return;
        }
        // Twice a day is enough for a number that settles overnight.
        $same->update(['state' => 'ok', 'read_at' => now(), 'next_at' => now()->addHours(12)]);
    }
}
