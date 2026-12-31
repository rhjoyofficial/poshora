<?php

namespace App\Modules\Catalogue\Models;

use App\Modules\Stock\Models\Level;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * One thing that can be sold: a size, a colour, or the product itself.
 *
 * @property int $id
 * @property int $product_id
 * @property string $option1
 * @property string $option2
 * @property string|null $sku
 * @property string|null $barcode
 * @property int $price
 * @property int|null $offer_price
 * @property int|null $low_at
 * @property int|null $grams
 * @property bool $sell_without_stock
 * @property bool $active
 * @property int $position
 * @property-read Level $level
 * @property-read Product $product
 */
class Variant extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'product_id', 'option1', 'option2', 'sku', 'price', 'offer_price',
        'low_at', 'grams', 'barcode', 'sell_without_stock', 'active', 'position',
    ];

    protected $casts = [
        'price' => 'integer', 'offer_price' => 'integer', 'low_at' => 'integer', 'grams' => 'integer',
        'sell_without_stock' => 'boolean', 'active' => 'boolean',
    ];

    /** "Blue, 42", or an empty text for a product of one kind. */
    public function label(): string
    {
        return implode(', ', array_filter([$this->option1, $this->option2], fn (string $part) => $part !== ''));
    }

    /**
     * Pieces a buyer can order now. Null means no limit. A thing nobody has
     * counted yet is not for sale.
     */
    public function free(): ?int
    {
        return match (true) {
            $this->sell_without_stock => null,
            ! $this->level->counted => 0,
            default => max(0, $this->level->on_hand - $this->level->held),
        };
    }

    /** @return HasOne<Level, $this> */
    public function level(): HasOne
    {
        return $this->hasOne(Level::class);
    }

    /** @return BelongsTo<Product, $this> also one in the bin: old orders and costs still name it */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withoutGlobalScope('bin');
    }
}
