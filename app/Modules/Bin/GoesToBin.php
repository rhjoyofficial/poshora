<?php

namespace App\Modules\Bin;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * What lies in the bin is not found by any question, so no list can forget to leave it out.
 * The few places that still need it say so with withBinned().
 *
 * @mixin Model
 */
trait GoesToBin
{
    protected static function bootGoesToBin(): void
    {
        static::addGlobalScope('bin', function (Builder $query): void {
            $query->whereNull($query->getModel()->qualifyColumn('binned_at'));
        });
    }

    public function initializeGoesToBin(): void
    {
        $this->mergeCasts(['binned_at' => 'datetime']);
    }

    /** @return Builder<static> */
    public static function withBinned(): Builder
    {
        return static::query()->withoutGlobalScope('bin');
    }

    /** @return Builder<static> what can still be brought back */
    public static function inBin(): Builder
    {
        return static::withBinned()->where('binned_at', '>', now()->subDays(BinKind::DAYS));
    }
}
