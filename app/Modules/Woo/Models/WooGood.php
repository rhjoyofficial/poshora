<?php

namespace App\Modules\Woo\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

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
 * @property int|null $there
 * @property int|null $sent
 * @property Carbon|null $sent_at
 * @property bool $trouble their shop did not take our number
 */
class WooGood extends Model
{
    use BelongsToShop;

    protected $fillable = ['address', 'product', 'kind', 'name', 'sku', 'variant_id', 'by_hand', 'there', 'sent', 'sent_at', 'trouble'];

    protected $casts = ['product' => 'integer', 'kind' => 'integer', 'variant_id' => 'integer', 'by_hand' => 'boolean', 'there' => 'integer', 'sent' => 'integer', 'sent_at' => 'datetime', 'trouble' => 'boolean'];
}
