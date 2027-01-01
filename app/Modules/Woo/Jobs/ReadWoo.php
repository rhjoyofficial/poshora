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

    /** So often one second is begun again. */
    private const AGAIN = 5;

    private const AT = 'Y-m-d\TH:i:s';

    /** An order that was being saved when we asked last can carry an earlier time. */
    private const ONCE_MORE_SECONDS = 120;

    private const SECONDS = 75;

    /** The keys are not taken for an hour, or there is no good answer for a day. A wall in front of their site can say no for a while. */
    private const REFUSED = 6;

    private const SILENT = 144;

    /** Longer than this work may take. */
    private const BUSY_SECONDS = 130;

    /** Reading goes round in a circle. That is no progress, although the place is another one. */
    private bool $lost = false;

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
        $from = self::place($woo);
        try {
            if (! $this->changed($woo, $line, $take, $stock)) {
                $this->again($woo);

                return;
            }
            $this->waiting($woo, $line, $take);
            WooShop::query()->whereKey($woo->id)->update(['fails' => 0, 'answered_at' => DB::raw('now()')]);
            // Only now: a number that leaves out a sale of a minute ago would sell the same piece twice.
            $woo->stock_on && $stock->send($woo);
        } catch (WooFailed $e) {
            // There was more than fits into one turn.
            $e->why === 'silent' && ! $this->lost && self::place($woo) !== $from ? $this->again($woo) : $this->missed($woo, $e->why);

            return;
        }
        if (WooShop::query()->whereKey($woo->id)->where(fn ($q) => $q->whereNull('goods_at')->orWhere('goods_at', '<', DB::raw("now() - interval '1 day'")))->update(['goods_at' => DB::raw('now()')]) === 1) {
            ReadWooGoods::dispatch($woo->shop_id, $woo->id);
        }
    }

    /** How far it has come, to see whether a turn was of any use. */
    private static function place(WooShop $woo): string
    {
        return (string) json_encode([$woo->read_until?->getTimestamp(), $woo->read_mark]);
    }

    private function again(WooShop $woo): void
    {
        WooShop::query()->whereKey($woo->id)->update(['next_at' => WooShop::now()]);
    }

    /**
     * In the order in which they were changed, each time from the last one on. Never by pages: an order that
     * is changed between two pages moves to the end, all the others move up, and one of them is never seen.
     *
     * @return bool whether everything has been read
     *
     * @throws WooFailed
     */
    private function changed(WooShop $woo, WooLine $line, TakeWooOrder $take, WooStock $stock): bool
    {
        $before = $woo->read_until?->copy()->utc()->format(self::AT) ?? '';
        $mark = $woo->read_mark ?? ['after' => $before === '' ? null : self::later($before, -self::ONCE_MORE_SECONDS), 'second' => null, 'skip' => 0, 'last' => 0, 'again' => 0, 'top' => null];
        for ($turn = 1; $turn <= self::MOST_PAGES; $turn++) {
            $said = $line->ask($woo, 'GET', 'orders', [...self::part($mark), 'per_page' => self::PAGE, 'dp' => 2, '_fields' => TheirOrder::FIELDS]);
            if ($mark['last'] > 0 && self::number($said[0] ?? null) !== $mark['last']) {
                // One of this second was changed meanwhile, and the others moved up. So this second from its beginning.
                // A site that does not know how to go on from the middle would keep us there for ever.
                $this->lost = $mark['again'] >= self::AGAIN;
                $mark = ['skip' => 0, 'last' => 0, 'again' => $this->lost ? 0 : $mark['again'] + 1] + $mark;
                $woo->update(['read_mark' => $mark]);
                if ($this->lost) {
                    throw new WooFailed('silent');
                }

                continue;
            }
            $top = $real = null;
            $now = now()->utc()->format(self::AT);
            foreach ($said as $one) {
                $their = is_array($one) ? TheirOrder::read($one) : null;
                if ($their === null) {
                    continue;
                }
                $woo->first_after !== null && $their->number > $woo->first_after && $take($woo, $their);
                // Also an old order: when it is cancelled, the goods go back on their shelf.
                $their->changedAt() !== null && $their->changedAt() <= $before || $stock->touched($woo, $their);
                $top = max($top, $their->changedAt());
                // A wrong clock can have written a day that is still to come. Going on from there, no new order would be seen.
                $real = $their->changedAt() > $now ? $real : max($real, $their->changedAt());
            }
            $isWhole = count($said) >= self::PAGE;
            // WooCommerce can leave out an order that it can not open. Then there are less than asked for, and still more to come.
            $isFull = $isWhole || (($said !== [] || $mark['second'] !== null) && $line->total() > max(0, $mark['skip'] - 1) + self::PAGE);
            $mark = self::next(['top' => max($mark['top'], $real)] + $mark, $top, $isFull, $isWhole ? self::number(array_last($said)) : 0);
            if ($mark['after'] === 'end') {
                $at = $mark['top'] === null ? null : Carbon::parse($mark['top'], 'UTC');
                $woo->update(['read_mark' => null, ...($at === null || ($woo->read_until !== null && $at->lessThanOrEqualTo($woo->read_until)) ? [] : ['read_until' => $at])]);

                return true;
            }
            $woo->update(['read_mark' => $mark]);
        }

        return false;
    }

    /**
     * What is asked for next. When more orders were changed in one second than fit into one answer, that
     * second is read by the numbers of the orders. Each answer then begins with the last one of the answer before.
     *
     * @param  array{after: string|null, second: string|null, skip: int, last: int, again: int, top: string|null}  $mark
     * @return array<string, string|int>
     */
    private static function part(array $mark): array
    {
        if ($mark['second'] !== null) {
            return ['modified_after' => self::later($mark['second'], -1), 'modified_before' => self::later($mark['second'], 1), 'dates_are_gmt' => 'true', 'orderby' => 'id', 'order' => 'asc', 'offset' => max(0, $mark['skip'] - 1)];
        }

        return ($mark['after'] === null ? [] : ['modified_after' => $mark['after'], 'dates_are_gmt' => 'true']) + ['orderby' => 'modified', 'order' => 'asc'];
    }

    /**
     * @param  array{after: string|null, second: string|null, skip: int, last: int, again: int, top: string|null}  $mark
     * @param  string|null  $top  the latest change in this answer
     * @param  int  $last  the number of its last order, 0 when some were left out and the place is not sure
     * @return array{after: string|null, second: string|null, skip: int, last: int, again: int, top: string|null} "end" when there is nothing more
     *
     * @throws WooFailed
     */
    private static function next(array $mark, ?string $top, bool $isFull, int $last): array
    {
        $after = $mark['after'];
        if ($mark['second'] !== null) {
            return $isFull ? ['skip' => max(0, $mark['skip'] - 1) + self::PAGE, 'last' => $last] + $mark : ['after' => $mark['second'], 'second' => null, 'skip' => 0, 'last' => 0, 'again' => 0] + $mark;
        }
        if (! $isFull) {
            return ['after' => 'end'] + $mark;
        }
        if ($top === null || ($after !== null && $top <= $after)) {
            // Their site does not know how to leave out the older ones. Without an end that would be read for ever.
            throw new WooFailed('silent');
        }
        // The last second once more: not all of it may have been in this answer.
        $almost = self::later($top, -1);

        return ($after !== null && $almost <= $after ? ['second' => $top] : ['after' => $almost]) + $mark;
    }

    private static function later(string $at, int $seconds): string
    {
        return Carbon::parse($at, 'UTC')->addSeconds($seconds)->format(self::AT);
    }

    private static function number(mixed $one): int
    {
        return is_array($one) && is_int($one['id'] ?? null) ? $one['id'] : 0;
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
