<?php

namespace App\Modules\Ads\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * What one campaign cost on one day. The database works out the taka and keeps the rate of that day.
 *
 * @property int $id
 * @property int $campaign_id
 * @property string $day
 * @property numeric-string $spend
 * @property string $currency
 * @property numeric-string $rate
 * @property int $amount
 * @property 'read'|'typed' $how
 */
class AdDay extends Model
{
    use BelongsToShop;

    public $timestamps = false;

    protected $fillable = ['campaign_id', 'day', 'spend', 'currency', 'rate', 'amount', 'how', 'by_name'];

    protected $casts = ['amount' => 'integer'];
}
