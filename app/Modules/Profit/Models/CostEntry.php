<?php

namespace App\Modules\Profit\Models;

use App\Modules\Catalogue\Models\Product;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Money spent on a day that is not goods and not a courier. Never edited: a wrong one gets a counter line.
 *
 * @property int $id
 * @property string $day
 * @property value-of<CostEntry::KINDS> $kind
 * @property int $amount
 * @property int|null $product_id only for ads
 * @property string|null $note
 * @property int|null $undoes
 * @property string|null $by_name
 * @property Carbon $created_at
 * @property-read Product|null $product
 */
class CostEntry extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    public const KINDS = ['ads', 'packing', 'staff', 'rent', 'other'];

    protected $fillable = ['once_key', 'day', 'kind', 'amount', 'product_id', 'note', 'undoes', 'by_name'];

    protected $casts = ['amount' => 'integer', 'product_id' => 'integer', 'undoes' => 'integer'];

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withoutGlobalScope('bin');
    }
}
