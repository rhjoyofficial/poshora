<?php

namespace App\Modules\Payouts\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * What a courier still owed for one parcel and the shop has let go.
 *
 * @property int $id
 * @property int $parcel_id
 * @property int $amount
 * @property string $why
 */
class PayoutAccept extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = ['parcel_id', 'amount', 'why', 'by_name'];

    protected $casts = ['parcel_id' => 'integer', 'amount' => 'integer'];
}
