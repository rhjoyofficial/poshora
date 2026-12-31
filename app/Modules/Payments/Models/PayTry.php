<?php

namespace App\Modules\Payments\Models;

use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Contracts\PaidFor;
use App\Modules\Payments\ForOrder;
use App\Modules\Payments\PayFailed;
use App\Modules\Payments\PayKeys;
use App\Modules\Plans\ForBill;
use App\Modules\Plans\Ours;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * One time that a buyer went to pay.
 *
 * made: the page is open and no money has moved. paying: the money is being taken right now.
 * unsure: it was asked for and nobody knows yet. paid, failed: the end.
 *
 * @property int $id
 * @property int|null $order_id
 * @property int|null $bill_id a bill of ours, which the shop pays
 * @property int|null $account_id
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
 * @property Carbon|null $settled_at
 * @property Carbon|null $next_ask_at
 * @property int $asked
 * @property Carbon $created_at
 * @property-read PayAccount|null $account
 * @property-read Order|null $order
 */
class PayTry extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = [
        'order_id', 'bill_id', 'account_id', 'invoice', 'once_key', 'amount', 'state', 'payment_id', 'link', 'trx_id', 'credited', 'fee', 'may_go_back',
        'reason', 'tried_at', 'paid_at', 'placed_at', 'settled_at', 'next_ask_at', 'asked',
    ];

    protected $attributes = ['state' => 'made', 'asked' => 0];

    protected $casts = [
        'amount' => 'integer', 'credited' => 'integer', 'fee' => 'integer', 'may_go_back' => 'integer', 'asked' => 'integer',
        'tried_at' => 'datetime', 'paid_at' => 'datetime', 'placed_at' => 'datetime', 'settled_at' => 'datetime', 'next_ask_at' => 'datetime',
    ];

    /**
     * Nobody asks any more and it has no end, or the money is there and its order did not take it.
     *
     * @return Builder<self>
     */
    public static function forAPerson(): Builder
    {
        return self::query()->whereNotNull('order_id')->where(fn (Builder $some) => $some
            ->where(fn (Builder $one) => $one->where('state', 'unsure')->whereNull('next_ask_at'))
            ->orWhereHas('backs', fn (Builder $back) => $back->where('state', 'unsure')->whereNull('next_ask_at'))
            ->orWhereIn('id', self::withoutPlace()->select('id')));
    }

    /**
     * The money came, stands on no order, has not gone back and nobody has settled it.
     *
     * @return Builder<self>
     */
    public static function withoutPlace(): Builder
    {
        return self::query()->where('state', 'paid')->whereNull('placed_at')->whereNull('settled_at')
            ->whereRaw("amount > (select coalesce(sum(b.amount), 0) from pay_backs b where b.try_id = pay_tries.id and b.state <> 'failed')");
    }

    public function paidFor(): PaidFor
    {
        return $this->bill_id !== null ? new ForBill($this->bill_id) : new ForOrder((int) $this->order_id);
    }

    /** The keys of the account that this payment went to. Null when they are gone. */
    public function words(): ?PayKeys
    {
        return match (true) {
            $this->bill_id !== null => Ours::keys(),
            $this->account?->keys === null => null,
            default => $this->account->words(),
        };
    }

    public function turnedAway(PayFailed $e): void
    {
        $this->account?->turnedAway($e);
        if ($this->bill_id !== null && $e->why === 'keys') {
            Log::critical('bKash does not accept our own keys, so no shop can pay its bill.');
        }
    }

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
