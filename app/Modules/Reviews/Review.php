<?php

namespace App\Modules\Reviews;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Orders\Models\Order;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What a buyer says about a product that arrived and stayed. The shop can answer it, and hide it
 * for one of a few reasons. It cannot write or change one.
 *
 * @property int $id
 * @property int $order_id
 * @property int $product_id
 * @property int $stars
 * @property string $name
 * @property string|null $words
 * @property list<string> $photos names in the closed store
 * @property string $state shown, held or hidden
 * @property string|null $reason
 * @property string|null $answer
 * @property Carbon $created_at
 * @property Carbon|null $answered_at
 * @property-read Order $order
 * @property-read Product $product
 */
class Review extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    public const LONGEST = 600;

    /** Why one may be hidden. "The buyer is not happy" is none of them. */
    public const REASONS = ['insult', 'private', 'other', 'advert'];

    protected $fillable = ['order_id', 'product_id', 'stars', 'name', 'words', 'photos', 'state', 'reason', 'answer'];

    protected $casts = ['stars' => 'integer', 'photos' => 'array', 'created_at' => 'datetime', 'answered_at' => 'datetime'];

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withoutGlobalScope('bin');
    }
}
