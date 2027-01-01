<?php

namespace App\Modules\Woo\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An order of the WooCommerce shop, and what became of it here.
 *
 * @property int $id
 * @property int $shop_id
 * @property string $address
 * @property int $number
 * @property string $shown the number that the seller sees there
 * @property string $there their word for how far it is
 * @property bool $paid
 * @property int|null $total
 * @property 'waits'|'made'|'left' $state
 * @property 'goods'|'buyer'|'money'|'big'|'plan'|'state'|'fault'|'silent'|null $why
 * @property list<int> $missing
 * @property array<int, int> $goods pieces by our size, while it waits
 * @property int|null $order_id
 * @property string $once_key
 * @property Carbon $tried_at
 */
class WooOrder extends Model
{
    use BelongsToShop;

    protected $fillable = ['address', 'number', 'shown', 'there', 'paid', 'total', 'state', 'why', 'missing', 'goods', 'order_id', 'tried_at'];

    protected $hidden = ['once_key'];

    protected $casts = ['number' => 'integer', 'paid' => 'boolean', 'total' => 'integer', 'missing' => 'array', 'goods' => 'array', 'order_id' => 'integer', 'tried_at' => 'datetime'];
}
