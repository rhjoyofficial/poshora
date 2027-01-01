<?php

namespace App\Modules\Woo\Jobs;

use App\Modules\Shops\Models\Shop;
use App\Modules\Woo\Models\WooGood;
use App\Modules\Woo\Models\WooShop;
use App\Modules\Woo\TheirOrder;
use App\Modules\Woo\WooFailed;
use App\Modules\Woo\WooHooks;
use App\Modules\Woo\WooLine;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;

/** The keys have come. Tries them, and asks the shop to tell us about orders. */
final class CheckWoo implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 100;

    public function __construct(public readonly int $shopId, public readonly int $wooId) {}

    public function handle(Tenant $tenant, WooLine $line, WooHooks $hooks): void
    {
        // Switched off for all: also what was waiting already goes nowhere.
        $shop = WooShop::isOffered() ? Shop::query()->find($this->shopId) : null;
        $shop === null || $tenant->run($shop, function () use ($line, $hooks): void {
            $woo = WooShop::query()->whereKey($this->wooId)->where('state', 'checks')->first();
            if ($woo === null) {
                return;
            }
            try {
                $newest = $line->ask($woo, 'GET', 'orders', ['per_page' => 1, 'orderby' => 'id', 'order' => 'desc', '_fields' => 'id']);
                // What was changed before the joining is none of ours. A large shop would be read for hours.
                // Only the first time: after a stop all that was made in between is still to come.
                $latest = $woo->first_after !== null ? [] : $line->ask($woo, 'GET', 'orders', ['per_page' => 1, 'orderby' => 'modified', 'order' => 'desc', '_fields' => 'id,status,date_modified_gmt']);
                $hooks->set($woo);
            } catch (WooFailed $e) {
                if ($e->why === 'silent' && $this->job !== null && $this->attempts() < $this->tries) {
                    $this->release(30);

                    return;
                }
                $this->become($woo, 'stopped', $e->why);

                return;
            }
            $number = is_array($newest[0] ?? null) && is_int($newest[0]['id'] ?? null) ? $newest[0]['id'] : 0;
            $changed = is_array($latest[0] ?? null) ? TheirOrder::read($latest[0])?->changedAt() : null;
            // Nobody knows what happened to their numbers in the meantime.
            WooGood::query()->where('address', $woo->address)->whereNotNull('sent')->update(['sent' => null]);
            // Joined again after a stop: what was missed in between is still ours.
            $this->become($woo, 'on', null, ['first_after' => $woo->first_after ?? $number, 'read_until' => $woo->read_until ?? ($changed === null ? null : self::past(Carbon::parse($changed, 'UTC'))), 'read_mark' => null, 'next_at' => WooShop::now(), 'fails' => 0]);
        });
    }

    /** @param array<string, mixed> $more */
    private function become(WooShop $woo, string $state, ?string $fault, array $more = []): void
    {
        // The seller may have left in the meantime. Then there is nothing to change.
        WooShop::query()->whereKey($woo->id)->where('state', 'checks')->update(['state' => $state, 'fault' => $fault, ...$more]);
    }

    /** A wrong clock can have written a day that is still to come. Then a day back: theirs may also be slow. */
    private static function past(Carbon $at): Carbon
    {
        return $at->isFuture() ? now()->subDay() : $at;
    }
}
