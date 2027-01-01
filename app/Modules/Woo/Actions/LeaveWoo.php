<?php

namespace App\Modules\Woo\Actions;

use App\Modules\Woo\Models\WooShop;
use App\Modules\Woo\WooFailed;
use App\Modules\Woo\WooHooks;
use App\Support\Audit\AuditLog;
use Illuminate\Support\Facades\DB;

/** Ends the joining. What came from there stays. */
final class LeaveWoo
{
    /** So long the seller waits for their own site. What we cannot take back there knocks at a closed door and stops by itself. */
    private const SECONDS = 8;

    public function __construct(private readonly WooHooks $hooks, private readonly AuditLog $audit) {}

    /** @param bool $stranger somebody else than the owner came back from that shop */
    public function __invoke(bool $stranger = false): void
    {
        $shop = WooShop::mine();
        if ($shop === null) {
            return;
        }
        if (in_array($shop->state, ['checks', 'on', 'stopped'], true)) {
            try {
                $this->hooks->remove($shop, microtime(true) + self::SECONDS);
            } catch (WooFailed) {
                // Their site is gone or the keys are dead. Here it ends all the same.
            }
        }
        DB::transaction(function () use ($shop, $stranger): void {
            WooShop::query()->whereKey($shop->id)->delete() > 0 && $this->audit->write($stranger ? 'woo.stranger' : 'woo.left', $shop, ['address' => $shop->address], null);
        });
    }
}
