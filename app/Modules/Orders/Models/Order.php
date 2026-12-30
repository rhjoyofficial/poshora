<?php

namespace App\Modules\Orders\Models;

use App\Modules\Orders\Enums\OrderState;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $number
 * @property string $token
 * @property string $once_key
 * @property int $customer_id
 * @property string $name
 * @property string $phone
 * @property string $address
 * @property string $area
 * @property string|null $note
 * @property int $subtotal
 * @property int $discount
 * @property int $delivery
 * @property int $total
 * @property int|null $coupon_id
 * @property string|null $coupon_code
 * @property string $pay_by
 * @property OrderState $state
 * @property string $source
 * @property int|null $landing_page_id
 * @property int $lowered
 * @property int $asked_advance
 * @property int $paid
 * @property int $version
 * @property Carbon $created_at
 * @property Carbon|null $confirmed_at
 * @property Carbon|null $sent_at
 * @property Carbon|null $delivered_at
 * @property Carbon|null $ended_at
 * @property-read Collection<int, OrderLine> $lines
 * @property-read Collection<int, OrderEvent> $events
 * @property-read Collection<int, OrderPayment> $payments
 */
class Order extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'token', 'once_key', 'customer_id', 'name', 'phone', 'address', 'area', 'note',
        'subtotal', 'discount', 'delivery', 'total', 'coupon_id', 'coupon_code', 'source', 'landing_page_id',
        'lowered', 'asked_advance', 'state',
    ];

    protected $casts = [
        'number' => 'integer', 'subtotal' => 'integer', 'discount' => 'integer',
        'delivery' => 'integer', 'total' => 'integer', 'lowered' => 'integer', 'asked_advance' => 'integer',
        'paid' => 'integer', 'version' => 'integer', 'state' => OrderState::class,
        'confirmed_at' => 'datetime', 'sent_at' => 'datetime', 'delivered_at' => 'datetime', 'ended_at' => 'datetime',
    ];

    /** @return HasMany<OrderLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(OrderLine::class)->orderBy('id');
    }

    /** @return HasMany<OrderEvent, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(OrderEvent::class)->orderBy('id');
    }

    /** @return HasMany<OrderPayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(OrderPayment::class)->orderBy('id');
    }

    /** @return array<int, int> variant id => pieces */
    public function pieces(): array
    {
        return $this->lines->pluck('quantity', 'variant_id')->map(fn ($pieces) => (int) $pieces)->all();
    }

    /** What is still to be taken at the door. */
    public function toCollect(): int
    {
        return $this->total - $this->paid;
    }
}
