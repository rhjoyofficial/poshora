<?php

namespace App\Modules\Design;

use App\Modules\Design\Models\CreditMove;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** What a shop has left for wishes. The database adds it up and never lets it go under zero. */
final class Credits
{
    public function __construct(private readonly Tenant $tenant) {}

    public function balance(): int
    {
        $left = DB::table('shop_credits')->where('shop_id', $this->tenant->requireShopId())->value('balance');

        // A shop that never asked for anything has its first ones still to come.
        return is_numeric($left) ? (int) $left : self::start();
    }

    /** The most that one wish can cost now. */
    public function most(): int
    {
        return min((int) config('poshora.design.most'), $this->balance());
    }

    /**
     * Puts credits aside for a wish. Whoever calls holds the lock on the front of the shop.
     *
     * @throws DesignRefused
     */
    public function hold(int $turn, int $many): void
    {
        CreditMove::query()->where('kind', 'start')->exists() || CreditMove::query()->create(['kind' => 'start', 'amount' => self::start()]);

        try {
            DB::transaction(fn () => CreditMove::query()->create(['turn_id' => $turn, 'kind' => 'held', 'amount' => -$many]));
        } catch (QueryException $e) {
            throw $e->getCode() === '23514' ? new DesignRefused('no_credits') : $e;
        }
    }

    /** What was not needed comes back. Gives what is really paid. */
    public function settle(int $turn, int $used): int
    {
        $held = -(int) CreditMove::query()->where('turn_id', $turn)->where('kind', 'held')->sum('amount');
        $used = min($used, $held);
        $held === $used || CreditMove::query()->create(['turn_id' => $turn, 'kind' => 'back', 'amount' => $held - $used]);

        return $used;
    }

    private static function start(): int
    {
        return (int) config('poshora.design.start');
    }
}
