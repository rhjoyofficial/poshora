<?php

namespace App\Modules\Design;

use App\Modules\Balance\Wallet;
use App\Modules\Design\Models\CreditMove;
use App\Modules\Design\Models\Turn;
use App\Support\Day;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What a shop has for wishes. First the ones we gave, which end after 90 days, then its own
 * money. The database adds both up and never lets them go under zero.
 */
final class Credits
{
    public const DAYS = 90;

    public function __construct(private readonly Tenant $tenant) {}

    public function balance(): int
    {
        return $this->free() + (int) Wallet::enoughFor('wish');
    }

    /** What is left of the ones we gave. */
    public function free(): int
    {
        $left = DB::table('shop_credits')->where('shop_id', $this->tenant->requireShopId())->value('balance');

        // A shop that never asked for anything has its first ones still to come, unless its owner had them in another shop.
        return is_numeric($left) ? (int) $left : (DB::scalar('select had_credits()') === true ? 0 : self::start());
    }

    /** The last day on which the free ones surely count: they end in the night after their time is over. Null while they are not begun. */
    public function freeUntil(): ?string
    {
        $began = DB::table('credit_moves')->where('shop_id', $this->tenant->requireShopId())->where('kind', 'start')->value('created_at');

        return is_string($began) ? Day::first(Carbon::parse($began)->addDays(self::DAYS - 1)) : null;
    }

    /** The most that one wish can cost now. */
    public function most(): int
    {
        $most = (int) config('poshora.design.most');

        // When a wish costs nothing there is nothing to run out of.
        return Wallet::price('wish') === 0 ? $most : min($most, $this->balance());
    }

    /**
     * Puts credits aside for a wish. Whoever calls holds the lock on the front of the shop.
     *
     * @throws DesignRefused
     */
    public function hold(int $turn, int $many): void
    {
        CreditMove::query()->where('kind', 'start')->exists() || CreditMove::query()->create(['kind' => 'start', 'amount' => self::start()]);

        $free = min($many, $this->free());
        try {
            DB::transaction(function () use ($turn, $many, $free): void {
                $free === 0 || CreditMove::query()->create(['turn_id' => $turn, 'kind' => 'held', 'amount' => -$free]);
                $many === $free || DB::select('select pay_for_wish(?, ?)', [$turn, $many - $free]);
            });
        } catch (QueryException $e) {
            // An SMS may have taken the last money a moment ago.
            throw in_array($e->getCode(), ['23514', 'PS013'], true) ? new DesignRefused('no_credits') : $e;
        }
    }

    /** How many wishes of the last day were sent to the writer and brought nothing. */
    public function emptyToday(): int
    {
        return Turn::query()->where('way', 'chat')->where('state', 'done')->where('used', 0)->where('created_at', '>', now()->subDay())
            // Simple questions are answered here, and nothing is put aside for them.
            ->where(fn ($query) => $query
                ->whereIn('id', CreditMove::query()->where('kind', 'held')->select('turn_id'))
                ->orWhereIn('id', DB::table('wallet_moves')->where('shop_id', $this->tenant->requireShopId())->where('kind', 'held')->select('turn_id')))
            ->count();
    }

    /** What was not needed comes back, the shop's own money first. Gives what is really paid. */
    public function settle(int $turn, int $used): int
    {
        $free = -(int) CreditMove::query()->where('turn_id', $turn)->where('kind', 'held')->sum('amount');
        $own = (int) DB::table('wallet_moves')->where('shop_id', $this->tenant->requireShopId())->where('turn_id', $turn)->where('kind', 'held')->sum('units');
        $ofFree = min($used, $free);
        $ofOwn = min($used - $ofFree, $own);
        $free === $ofFree || CreditMove::query()->create(['turn_id' => $turn, 'kind' => 'back', 'amount' => $free - $ofFree]);
        $own === $ofOwn || DB::select('select settle_wish(?, ?)', [$turn, $ofOwn]);

        return $ofFree + $ofOwn;
    }

    private static function start(): int
    {
        return (int) config('poshora.design.start');
    }
}
