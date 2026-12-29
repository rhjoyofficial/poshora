<?php

namespace App\Modules\Orders\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $order_id
 * @property int $variant_id
 * @property string $name
 * @property string $label
 * @property string|null $photo
 * @property int $price
 * @property int $quantity
 */
class OrderLine extends Model
{
    use BelongsToShop;

    public $timestamps = false;

    protected $fillable = ['order_id', 'variant_id', 'name', 'label', 'photo', 'price', 'quantity'];

    protected $casts = ['price' => 'integer', 'quantity' => 'integer'];
}
