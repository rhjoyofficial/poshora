<?php

namespace App\Modules\Plans\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What a shop pays us. The sums are set by the database, and only a payment makes it a paid one.
 *
 * @property int $id
 * @property 'plan'|'balance'|'name'|'renew' $what
 * @property string|null $name
 * @property string|null $plan
 * @property int $months
 * @property int $price
 * @property int $amount
 * @property int $vat
 * @property int $carried
 * @property 'open'|'paid' $state
 * @property string|null $number
 * @property string|null $to_name
 * @property string|null $from_day
 * @property string|null $until_day
 * @property int|null $try_id
 * @property Carbon|null $paid_at
 */
class Bill extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = ['once_key', 'what', 'plan', 'months', 'price', 'name'];

    protected $casts = ['months' => 'integer', 'price' => 'integer', 'amount' => 'integer', 'vat' => 'integer', 'carried' => 'integer', 'paid_at' => 'datetime'];
}
