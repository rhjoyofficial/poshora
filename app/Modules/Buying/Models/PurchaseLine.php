<?php

namespace App\Modules\Buying\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $purchase_id
 * @property int $variant_id
 * @property string $name as it was called that day
 * @property string $label
 * @property int $quantity
 * @property int $amount for all its pieces
 * @property int $share its part of the transport
 */
class PurchaseLine extends Model
{
    use BelongsToShop;

    public $timestamps = false;

    protected $fillable = ['purchase_id', 'variant_id', 'name', 'label', 'quantity', 'amount', 'share'];

    protected $casts = ['variant_id' => 'integer', 'quantity' => 'integer', 'amount' => 'integer', 'share' => 'integer'];
}
