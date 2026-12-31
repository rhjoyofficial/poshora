<?php

namespace App\Modules\Payments\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Money on its way back to the buyer.
 *
 * @property int $id
 * @property int $try_id
 * @property string $once_key
 * @property int $amount
 * @property 'asking'|'unsure'|'done'|'failed' $state
 * @property string|null $trx_id
 * @property string|null $reason
 * @property string|null $by_name
 * @property Carbon|null $done_at
 * @property Carbon|null $next_ask_at
 * @property int $asked
 * @property Carbon $created_at
 * @property-read PayTry $try
 */
class PayBack extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = ['try_id', 'once_key', 'amount', 'state', 'trx_id', 'reason', 'by_name', 'done_at', 'next_ask_at', 'asked'];

    protected $attributes = ['state' => 'asking', 'asked' => 0];

    protected $casts = ['amount' => 'integer', 'asked' => 'integer', 'done_at' => 'datetime', 'next_ask_at' => 'datetime'];

    /** @return BelongsTo<PayTry, $this> */
    public function try(): BelongsTo
    {
        return $this->belongsTo(PayTry::class, 'try_id');
    }
}
