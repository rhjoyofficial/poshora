<?php

namespace App\Modules\Orders\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The day on which somebody wants to come back to an order. The database adds who and when.
 *
 * @property int $order_id
 * @property string $due_on
 * @property string|null $note
 * @property string|null $by_name
 * @property-read Order $order
 */
class FollowUp extends Model
{
    use BelongsToShop;

    protected $table = 'followups';

    protected $primaryKey = 'order_id';

    public $incrementing = false;

    public const UPDATED_AT = null;

    protected $fillable = ['order_id', 'due_on', 'note', 'by_name'];

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
