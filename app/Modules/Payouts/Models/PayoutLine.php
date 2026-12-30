<?php

namespace App\Modules\Payouts\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $payout_id
 * @property int $place
 * @property string|null $code
 * @property string|null $about
 * @property int|null $parcel_id
 * @property int $collected
 * @property int $charge
 * @property int $fee
 * @property int $paid
 * @property list<string> $faults
 */
class PayoutLine extends Model
{
    use BelongsToShop;

    public $timestamps = false;

    protected $fillable = ['payout_id', 'place', 'code', 'about', 'parcel_id', 'collected', 'charge', 'fee', 'paid', 'faults'];

    protected $casts = ['parcel_id' => 'integer', 'collected' => 'integer', 'charge' => 'integer', 'fee' => 'integer', 'paid' => 'integer', 'faults' => 'array'];
}
