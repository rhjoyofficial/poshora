<?php

namespace App\Modules\Stock\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * Pieces kept aside for one order.
 *
 * @property int $id
 * @property int $variant_id
 * @property int $quantity
 * @property string $state
 */
class Hold extends Model
{
    use BelongsToShop;

    protected $table = 'stock_holds';

    public $timestamps = false;

    protected $fillable = ['variant_id', 'quantity', 'ref_type', 'ref_id'];
}
