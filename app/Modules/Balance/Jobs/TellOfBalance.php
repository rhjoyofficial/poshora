<?php

namespace App\Modules\Balance\Jobs;

use App\Modules\Balance\Wallet;
use App\Modules\Messages\OwnerSms;
use App\Modules\Shops\Models\Shop;
use App\Support\Money;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/** Little is left, or nothing: the owner hears each once, until money comes in again. */
final class TellOfBalance implements ShouldQueue
{
    use Queueable;

    // Perhaps it went out before the fault, and a second one costs money too.
    public int $tries = 1;

    /** @param 'low'|'empty' $how */
    public function __construct(public readonly int $shopId, public readonly string $how)
    {
        $this->onQueue('messages');
    }

    public function handle(Tenant $tenant, OwnerSms $owner): void
    {
        $shop = Shop::query()->find($this->shopId);
        if ($shop === null || $shop->status === 'closed') {
            return;
        }
        $left = $tenant->run($shop, function () use ($shop): ?int {
            // A shop that never had anything has no row to write on.
            $this->how === 'low' || DB::select('select open_wallet()');
            $mine = DB::table('wallets')->where('shop_id', $shop->id)->where(fn ($some) => $some->whereNull('told')->orWhere(fn ($one) => $one->where('told', 'low')->whereRaw("'empty' = ?", [$this->how])))->update(['told' => $this->how]);

            return $mine === 1 ? Wallet::left() : null;
        });
        $left === null ?: $owner->send($shop, "balance_$this->how", ['shop' => $shop->slug, 'left' => Money::show($left)]);
    }
}
