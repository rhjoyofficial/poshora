<?php

namespace App\Modules\Payments\Models;

use App\Modules\Orders\Models\Order;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One time that a buyer went to pay.
 *
 * made: the page is open and no money has moved. paying: the money is being taken right now.
 * unsure: it was asked for and nobody knows yet. paid, failed: the end.
 *
 * @property int $id
 * @property int $order_id
 * @property int $account_id
 * @property string $invoice
 * @property string $once_key
 * @property int $amount
 * @property 'made'|'paying'|'unsure'|'paid'|'failed' $state
 * @property string|null $payment_id
 * @property string|null $link
 * @property string|null $trx_id
 * @property int|null $credited
 * @property int|null $fee
 * @property int|null $may_go_back
 * @property string|null $reason
 * @property Carbon|null $tried_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $placed_at
 * @property Carbon|null $next_ask_at
 * @property int $asked
 * @property Carbon $created_at
 * @property-read PayAccount $account
 * @property-read Order $order
 */
class PayTry extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = [
        'order_id', 'account_id', 'invoice', 'once_key', 'amount', 'state', 'payment_id', 'link', 'trx_id', 'credited', 'fee', 'may_go_back',
        'reason', 'tried_at', 'paid_at', 'placed_at', 'next_ask_at', 'asked',
    ];

    protected $attributes = ['state' => 'made', 'asked' => 0];

    protected $casts = [
        'amount' => 'integer', 'credited' => 'integer', 'fee' => 'integer', 'may_go_back' => 'integer', 'asked' => 'integer',
        'tried_at' => 'datetime', 'paid_at' => 'datetime', 'placed_at' => 'datetime', 'next_ask_at' => 'datetime',
    ];

    /** @return BelongsTo<PayAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(PayAccount::class, 'account_id');
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return HasMany<PayBack, $this> */
    public function backs(): HasMany
    {
        return $this->hasMany(PayBack::class, 'try_id')->orderBy('id');
    }
}
