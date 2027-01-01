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
            // A joining that was begun once more and given up is where it was before: stopped, and it knows which orders are still to come.
            $ended = in_array($shop->state, ['asked', 'came'], true) && $shop->first_after !== null
                ? WooShop::query()->whereKey($shop->id)->update(['state' => 'stopped', 'fault' => 'refused', 'keys' => null, 'word_hash' => null, 'word_until' => null])
                : WooShop::query()->whereKey($shop->id)->delete();
            $ended > 0 && $this->audit->write($stranger ? 'woo.stranger' : 'woo.left', $shop, ['address' => $shop->address], null);
        });
    }
}
