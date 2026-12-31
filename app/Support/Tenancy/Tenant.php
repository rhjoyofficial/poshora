<?php

namespace App\Support\Tenancy;

use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Which shop, and which person, the current work belongs to.
 *
 * The answer is told to PostgreSQL as well. If it is missing there, the row
 * rules return nothing, so a forgotten shop shows an empty page and never
 * another shop's data.
 */
final class Tenant
{
    private ?int $shopId = null;

    private ?Member $seat = null;

    public function shopId(): ?int
    {
        return $this->shopId;
    }

    public function requireShopId(): int
    {
        return $this->shopId ?? throw new LogicException('No shop is chosen for this work.');
    }

    public function enter(?Shop $shop): void
    {
        $this->tellDatabase('app.shop_id', $shop?->id);
        $this->shopId = $shop?->id;
    }

    public function actAs(?int $personId): void
    {
        $this->tellDatabase('app.user_id', $personId);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function run(Shop $shop, callable $work): mixed
    {
        $before = $this->shopId;
        $this->enter($shop);

        try {
            return $work();
        } finally {
            $this->putBack($before);
        }
    }

    /**
     * For work that goes on after the person has left the page: it is still theirs.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function runFor(Shop $shop, Member $seat, callable $work): mixed
    {
        return $this->run($shop, function () use ($seat, $work): mixed {
            $this->seat = $seat;
            $this->actAs($seat->user_id);

            try {
                return $work();
            } finally {
                $this->seat = null;
                $this->actAs(null);
            }
        });
    }

    /** The person this work is done for, if nobody is at the page. */
    public function seat(): ?Member
    {
        return $this->seat;
    }

    public function forget(): void
    {
        $this->shopId = null;
        $this->seat = null;
        $this->tellDatabase('app.shop_id', null);
        $this->tellDatabase('app.user_id', null);
    }

    private function putBack(?int $shopId): void
    {
        $this->shopId = $shopId;

        try {
            $this->tellDatabase('app.shop_id', $shopId);
        } catch (QueryException $e) {
            // Inside a failed transaction no statement is accepted. The coming
            // rollback puts the old value back by itself.
            if (DB::transactionLevel() === 0) {
                throw $e;
            }
        }
    }

    private function tellDatabase(string $name, ?int $value): void
    {
        // Compiling a question pays for reports that run for minutes. For a page it only costs: a shop with
        // 5,000 products waited 0.3 seconds for it.
        DB::select("select set_config(?, ?, false), set_config('jit', 'off', false)", [$name, (string) $value]);
    }
}
