<?php

namespace App\Modules\Woo\Jobs;

use App\Modules\Shops\Models\Shop;
use App\Modules\Woo\Actions\TakeWooOrder;
use App\Modules\Woo\Models\WooOrder;
use App\Modules\Woo\Models\WooShop;
use App\Modules\Woo\TheirOrder;
use App\Modules\Woo\WooFailed;
use App\Modules\Woo\WooLine;
use App\Modules\Woo\WooStock;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Asks the WooCommerce shop what has changed, every ten minutes and after each message from there.
 * A message only makes it sooner: what it says is not used, so a late or double one does no harm.
 */
final class ReadWoo implements ShouldQueue
{
    use Queueable;

    private const PAGE = 50;

    private const MOST_PAGES = 40;

    /** An order that was being saved when we asked last can carry an earlier time. */
    private const ONCE_MORE_SECONDS = 120;

    private const SECONDS = 75;

    /** The keys are not taken for an hour, or there is no good answer for a day. A wall in front of their site can say no for a while. */
    private const REFUSED = 6;

    private const SILENT = 144;

    /** Longer than this work may take. */
    private const BUSY_SECONDS = 130;

    public int $tries = 1;

    public int $timeout = 110;

    public function __construct(public readonly int $shopId, public readonly int $wooId) {}

    public function handle(Tenant $tenant, WooLine $line, TakeWooOrder $take, WooStock $stock): void
    {
        // Switched off for all: also what was waiting already goes nowhere.
        $shop = WooShop::isOffered() ? Shop::query()->find($this->shopId) : null;
        $shop === null || $tenant->run($shop, function () use ($line, $take, $stock): void {
            $woo = WooShop::query()->whereKey($this->wooId)->where('state', 'on')->first();
            if ($woo === null) {
                return;
            }
            $mine = WooShop::query()->whereKey($woo->id)->where(fn ($q) => $q->whereNull('busy_until')->orWhere('busy_until', '<', DB::raw('now()')))
                ->update(['busy_until' => DB::raw("now() + interval '".self::BUSY_SECONDS." seconds'")]);
            if ($mine !== 1) {
                // Somebody reads already, perhaps from a moment before this news. So once more, soon.
                WooShop::query()->whereKey($woo->id)->update(['next_at' => WooShop::now()]);

                return;
            }
            try {
                $this->work($woo, $line, $take, $stock);
            } finally {
                WooShop::query()->whereKey($woo->id)->update(['busy_until' => null]);
            }
        });
    }

    private function work(WooShop $woo, WooLine $line, TakeWooOrder $take, WooStock $stock): void
    {
        $line->until(microtime(true) + self::SECONDS);
        $from = $woo->read_until?->getTimestamp();
        try {
            if (! $this->changed($woo, $line, $take, $stock)) {
                $this->again($woo);

                return;
            }
            $this->waiting($woo, $line, $take);
            // Only now: a number that leaves out a sale of a minute ago would sell the same piece twice.
            $woo->stock_on && $stock->send($woo);
            WooShop::query()->whereKey($woo->id)->update(['fails' => 0, 'answered_at' => DB::raw('now()')]);
        } catch (WooFailed $e) {
            // There was more than fits into one turn.
            $e->why === 'silent' && $woo->read_until?->getTimestamp() !== $from ? $this->again($woo) : $this->missed($woo, $e->why);

            return;
        }
        if (WooShop::query()->whereKey($woo->id)->where(fn ($q) => $q->whereNull('goods_at')->orWhere('goods_at', '<', DB::raw("now() - interval '1 day'")))->update(['goods_at' => DB::raw('now()')]) === 1) {
            ReadWooGoods::dispatch($woo->shop_id, $woo->id);
        }
    }

    private function again(WooShop $woo): void
    {
        WooShop::query()->whereKey($woo->id)->update(['next_at' => WooShop::now()]);
    }

    /**
     * @return bool whether everything has been read
     *
     * @throws WooFailed
     */
    private function changed(WooShop $woo, WooLine $line, TakeWooOrder $take, WooStock $stock): bool
    {
        $since = $woo->read_until === null ? [] : ['modified_after' => $woo->read_until->copy()->subSeconds(self::ONCE_MORE_SECONDS)->format('Y-m-d\TH:i:s'), 'dates_are_gmt' => 'true'];
        $before = $woo->read_until?->copy()->utc()->format('Y-m-d\TH:i:s') ?? '';
        for ($page = 1; $page <= self::MOST_PAGES; $page++) {
            $said = $line->ask($woo, 'GET', 'orders', [...$since, 'orderby' => 'modified', 'order' => 'asc', 'per_page' => self::PAGE, 'page' => $page, 'dp' => 2, '_fields' => TheirOrder::FIELDS]);
            $until = null;
            foreach ($said as $one) {
                $their = is_array($one) ? TheirOrder::read($one) : null;
                if ($their === null) {
                    continue;
                }
                $their->number > (int) $woo->first_after && $take($woo, $their);
                // Also an old order: when it is cancelled, the goods go back on their shelf.
                $their->changedAt() !== null && $their->changedAt() <= $before || $stock->touched($woo, $their);
                $until = max($until, $their->changedAt());
            }
            if ($until !== null) {
                $at = Carbon::parse($until, 'UTC');
                $woo->read_until !== null && $at->lessThanOrEqualTo($woo->read_until) || $woo->update(['read_until' => $at]);
            }
            if (count($said) < self::PAGE) {
                return true;
            }
        }

        return false;
    }

    /**
     * The ones that wait are tried again: the goods may be known by now, or the plan is paid.
     *
     * @throws WooFailed
     */
    private function waiting(WooShop $woo, WooLine $line, TakeWooOrder $take): void
    {
        $numbers = WooOrder::query()->where('address', $woo->address)->where('state', 'waits')->where('created_at', '>', DB::raw("now() - interval '30 days'"))
            ->orderBy('tried_at')->limit(self::PAGE)->pluck('number');
        if ($numbers->isEmpty()) {
            return;
        }
        foreach ($line->ask($woo, 'GET', 'orders', ['include' => $numbers->implode(','), 'per_page' => self::PAGE, 'dp' => 2, '_fields' => TheirOrder::FIELDS]) as $one) {
            $their = is_array($one) ? TheirOrder::read($one) : null;
            $their !== null && $numbers->contains($their->number) && $take($woo, $their);
        }
        // Deleted over there: to the end of the line.
        WooOrder::query()->where('address', $woo->address)->where('state', 'waits')->whereIn('number', $numbers)->update(['tried_at' => now()]);
    }

    private function missed(WooShop $woo, string $why): void
    {
        $fails = $woo->fails + 1;
        $ends = $fails >= ($why === 'refused' ? self::REFUSED : self::SILENT);
        WooShop::query()->whereKey($woo->id)->where('state', 'on')->update(['fails' => $ends ? 0 : $fails, ...($ends ? ['state' => 'stopped', 'fault' => $why] : [])]);
    }
}
