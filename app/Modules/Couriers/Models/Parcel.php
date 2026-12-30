<?php

namespace App\Modules\Couriers\Models;

use App\Modules\Couriers\Enums\CourierName;
use App\Modules\Couriers\Enums\Phase;
use App\Modules\Orders\Models\Order;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One try to send an order with a courier.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $order_id
 * @property int|null $account_id
 * @property string $courier
 * @property string $ref
 * @property 'booking'|'unsure'|'booked'|'refused'|'cancelled' $state
 * @property string|null $outside_id
 * @property string|null $code
 * @property int $collect
 * @property int $weight
 * @property string|null $note
 * @property string|null $area_id
 * @property string|null $area_name
 * @property int|null $charge
 * @property string|null $said
 * @property Phase $phase
 * @property Carbon|null $said_at
 * @property Carbon|null $next_ask_at
 * @property Carbon|null $knocked_at
 * @property int $asked
 * @property string|null $reason
 * @property Carbon $created_at
 * @property-read Order $order
 * @property-read CourierAccount|null $account
 */
class Parcel extends Model
{
    use BelongsToShop;

    public const ALIVE = ['booking', 'unsure', 'booked'];

    protected $fillable = [
        'order_id', 'account_id', 'courier', 'ref', 'state', 'outside_id', 'code', 'weight', 'note', 'area_id', 'area_name',
        'charge', 'said', 'phase', 'said_at', 'next_ask_at', 'asked', 'reason',
    ];

    protected $casts = [
        'collect' => 'integer', 'weight' => 'integer', 'charge' => 'integer', 'asked' => 'integer',
        'phase' => Phase::class, 'said_at' => 'datetime', 'next_ask_at' => 'datetime', 'knocked_at' => 'datetime',
    ];

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<CourierAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(CourierAccount::class);
    }

    /** @param Builder<self> $query */
    public function scopeAlive(Builder $query): void
    {
        $query->whereIn('state', self::ALIVE);
    }

    /** The courier's name for people. A name typed by hand is shown as it was typed. */
    public function courierLabel(): string
    {
        return $this->account_id === null ? $this->courier : (CourierName::tryFrom($this->courier)?->label() ?? $this->courier);
    }
}
