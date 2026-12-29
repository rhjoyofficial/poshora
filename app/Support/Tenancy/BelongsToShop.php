<?php

namespace App\Support\Tenancy;

use App\Modules\Shops\Models\Shop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * First of the two locks between shops. The second is in the database.
 *
 * @mixin Model
 */
trait BelongsToShop
{
    protected static function bootBelongsToShop(): void
    {
        static::addGlobalScope('shop', function (Builder $query): void {
            $query->where(
                $query->getModel()->qualifyColumn('shop_id'),
                app(Tenant::class)->requireShopId(),
            );
        });

        static::creating(function (Model $row): void {
            $row->setAttribute('shop_id', app(Tenant::class)->requireShopId());
        });
    }

    /** @return BelongsTo<Shop, $this> */
    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
