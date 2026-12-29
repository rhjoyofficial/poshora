<?php

namespace App\Modules\Orders\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What happened to an order. Only added to, never changed.
 *
 * @property int $id
 * @property int $order_id
 * @property string $kind
 * @property string|null $note
 * @property string|null $by_name
 * @property Carbon $created_at
 */
class OrderEvent extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = ['order_id', 'kind', 'note', 'by_name'];
}
