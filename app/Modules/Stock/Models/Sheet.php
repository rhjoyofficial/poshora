<?php

namespace App\Modules\Stock\Models;

use App\Modules\Catalogue\Models\Variant;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One look at the shelves, by one or more people. Nothing changes in the stock before it is closed.
 *
 * @property int $id
 * @property int|null $category_id null for the whole shop
 * @property string|null $category
 * @property string $state open, closed or left
 * @property string|null $by_name
 * @property Carbon $created_at
 * @property Carbon|null $ended_at
 */
class Sheet extends Model
{
    use BelongsToShop;

    protected $table = 'stock_sheets';

    public const UPDATED_AT = null;

    protected $fillable = ['category_id', 'category', 'state', 'user_id', 'by_name'];

    protected $casts = ['created_at' => 'datetime', 'ended_at' => 'datetime'];

    /** @return HasMany<SheetCount, $this> */
    public function counts(): HasMany
    {
        return $this->hasMany(SheetCount::class);
    }

    /** @return Builder<Variant> the sizes that belong on this sheet */
    public function sizes(): Builder
    {
        return Variant::query()->where('active', true)->whereHas('product', fn ($product) => $product->whereNull('binned_at')
            ->when($this->category_id !== null, fn ($some) => $some->where('category_id', $this->category_id)));
    }
}
