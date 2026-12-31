<?php

namespace App\Modules\Design\Models;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A price, a stock or "in the shop" as somebody asked for it in the chat. Nothing changes before a yes.
 *
 * @property int $id
 * @property int $turn_id
 * @property 'price'|'offer'|'show'|'stock' $kind
 * @property int $product_id
 * @property int|null $variant_id
 * @property int|null $before
 * @property int|null $after
 * @property 'open'|'done'|'left' $state
 * @property Carbon $created_at
 * @property-read Product $product
 * @property-read Variant|null $variant
 */
final class Offer extends Model
{
    use BelongsToShop;

    /** After so many minutes the numbers on the screen are too old to say yes to. */
    public const MINUTES = 30;

    public $timestamps = false;

    protected $table = 'design_offers';

    protected $fillable = ['turn_id', 'kind', 'product_id', 'variant_id', 'before', 'after', 'state'];

    protected $casts = ['before' => 'integer', 'after' => 'integer', 'created_at' => 'datetime'];

    public function isOld(): bool
    {
        return $this->created_at->lt(now()->subMinutes(self::MINUTES));
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withoutGlobalScope('bin');
    }

    /** @return BelongsTo<Variant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(Variant::class);
    }
}
