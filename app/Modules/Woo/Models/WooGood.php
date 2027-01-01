<?php

namespace App\Modules\Woo\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * One size of one product in the WooCommerce shop, and which of ours it is.
 *
 * @property int $id
 * @property int $shop_id
 * @property string $address
 * @property int $product
 * @property int $kind 0 for a product without sizes
 * @property string $name
 * @property string|null $sku
 * @property int|null $variant_id
 * @property bool $by_hand
 */
class WooGood extends Model
{
    use BelongsToShop;

    protected $fillable = ['address', 'product', 'kind', 'name', 'sku', 'variant_id', 'by_hand'];

    protected $casts = ['product' => 'integer', 'kind' => 'integer', 'variant_id' => 'integer', 'by_hand' => 'boolean'];
}
