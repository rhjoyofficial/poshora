<?php

namespace App\Modules\Payments\Models;

use App\Modules\Orders\Models\Order;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A buyer says that money was sent to a number of the shop. It is a word and no
 * money: only when somebody has seen it there does it count for the order.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $order_id
 * @property string $once_key
 * @property value-of<PayNumber::WAYS> $how
 * @property string $sent_to
 * @property string $trx capitals, without blanks
 * @property string $trx_key the same with one sign for those that look alike
 * @property string|null $sender
 * @property int $asked poisha for the order
 * @property int $charge what the sending costs, on top of it
 * @property int|null $came what really came
 * @property 'waiting'|'yes'|'no' $state
 * @property value-of<PayClaim::REASONS>|null $reason why it is "no"
 * @property bool $by_itself
 * @property string|null $by_name
 * @property Carbon|null $decided_at
 * @property Carbon $created_at
 * @property-read Order|null $order
 */
class PayClaim extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    /**
     * not_come: nothing is there, and the number is free again. went_back: it came, and the shop has sent it back.
     * written: it came, and somebody had written it on the order by hand.
     */
    public const REASONS = ['not_come', 'went_back', 'written'];

    protected $fillable = ['order_id', 'once_key', 'how', 'sent_to', 'trx', 'sender', 'asked', 'charge', 'came', 'state', 'reason', 'by_itself', 'by_name'];

    protected $casts = ['asked' => 'integer', 'charge' => 'integer', 'came' => 'integer', 'by_itself' => 'boolean', 'decided_at' => 'datetime', 'created_at' => 'datetime'];

    /** @return Builder<self> */
    public static function waiting(): Builder
    {
        return self::query()->where('state', 'waiting');
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** What of it is for the order. The charge is the price of the sending; whoever left it out has still paid for the goods. */
    public function forOrder(int $came): int
    {
        return $came <= $this->asked ? $came : max($this->asked, $came - $this->charge);
    }
}
