<?php

namespace App\Modules\Orders\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Money taken for an order before the parcel is opened. Only added to: a wrong
 * line is put right by a minus line. The database keeps the sum on the order.
 *
 * @property int $id
 * @property int $order_id
 * @property int $amount
 * @property string $how
 * @property string|null $reference
 * @property string|null $by_name
 * @property int|null $try_id
 * @property int|null $back_id
 * @property int|null $claim_id
 * @property Carbon $created_at
 */
class OrderPayment extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    public const WAYS = ['bkash', 'nagad', 'rocket', 'upay', 'cellfin', 'bank', 'cash'];

    protected $fillable = ['order_id', 'once_key', 'amount', 'how', 'reference', 'by_name', 'try_id', 'back_id', 'claim_id'];

    protected $casts = ['amount' => 'integer'];
}
