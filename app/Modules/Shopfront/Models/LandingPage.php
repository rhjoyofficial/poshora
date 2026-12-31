<?php

namespace App\Modules\Shopfront\Models;

use App\Modules\Bin\GoesToBin;
use App\Modules\Catalogue\Models\Product;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One product and one message, for an advert. The order starts right there.
 *
 * @property int $id
 * @property int $product_id
 * @property string $slug
 * @property string $headline
 * @property string|null $body
 * @property bool $live
 * @property Carbon|null $binned_at
 * @property-read Product $product
 */
class LandingPage extends Model
{
    use BelongsToShop, GoesToBin;

    protected $fillable = ['product_id', 'slug', 'headline', 'body', 'live'];

    protected $casts = ['live' => 'boolean'];

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withoutGlobalScope('bin');
    }
}
