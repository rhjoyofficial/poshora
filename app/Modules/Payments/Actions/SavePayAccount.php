<?php

namespace App\Modules\Payments\Actions;

use App\Modules\Payments\Contracts\PayDoor;
use App\Modules\Payments\Models\PayAccount;
use App\Modules\Payments\PayFailed;
use App\Modules\Payments\PayKeys;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Facades\DB;

/** The shop's own merchant account. Its keys come in once and are never shown again. */
final class SavePayAccount
{
    public function __construct(private readonly PayDoor $door, private readonly AuditLog $audit, private readonly Tenant $tenant) {}

    /**
     * Kept only after the company has accepted them.
     *
     * @param  array<string, string>  $keys
     *
     * @throws PayFailed
     */
    public function keys(#[\SensitiveParameter] array $keys): PayAccount
    {
        $this->door->check(PayKeys::from($keys));

        return DB::transaction(function () use ($keys): PayAccount {
            $this->oneAtATime();
            $now = PayAccount::current()->where('how', 'bkash')->first();
            $same = $now !== null && ($now->keys['username'] ?? null) === $keys['username'] && ($now->keys['app_key'] ?? null) === $keys['app_key'];
            $new = ['keys' => $keys, 'key_end' => mb_substr($keys['app_key'], -4), 'state' => 'ready'];
            if ($same) {
                $now->update($new);
            } else {
                // Payments of the account before can still be asked about and given back, with its own keys.
                $now?->update(['old_at' => now()]);
                $now = PayAccount::query()->create(['how' => 'bkash'] + $new);
            }
            $this->audit->write('pay.keys_saved', $now, null, ['key_end' => $now->key_end]);

            return $now;
        });
    }

    public function off(): void
    {
        DB::transaction(function (): void {
            $this->oneAtATime();
            $now = PayAccount::current()->first();
            if ($now !== null) {
                $now->update(['old_at' => now()]);
                $this->audit->write('pay.keys_removed', $now, ['key_end' => $now->key_end], null);
            }
        });
    }

    private function oneAtATime(): void
    {
        Shop::query()->whereKey($this->tenant->requireShopId())->lockForUpdate()->first();
    }
}
