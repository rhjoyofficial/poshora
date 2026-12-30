<?php

namespace App\Modules\Profit\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * What the courier took for an order, when somebody knows it better than the courier's first word.
 *
 * @property int $id
 * @property int $order_id
 * @property 'person'|'payout' $source
 * @property int $amount
 * @property string|null $by_name
 */
class OrderCost extends Model
{
    use BelongsToShop;

    protected $fillable = ['order_id', 'source', 'amount', 'by_name'];

    protected $casts = ['amount' => 'integer'];
}
