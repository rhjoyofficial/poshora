<?php

namespace App\Modules\Orders\Models;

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
 * @property string $state
 * @property string $source
 * @property int|null $landing_page_id
 * @property Carbon $created_at
 * @property-read Collection<int, OrderLine> $lines
 * @property-read Collection<int, OrderEvent> $events
 */
class Order extends Model
{
    use BelongsToShop;

    protected $fillable = [
        'token', 'once_key', 'customer_id', 'name', 'phone', 'address', 'area', 'note',
        'subtotal', 'discount', 'delivery', 'total', 'coupon_id', 'coupon_code', 'source', 'landing_page_id',
    ];

    protected $casts = [
        'number' => 'integer', 'subtotal' => 'integer', 'discount' => 'integer',
        'delivery' => 'integer', 'total' => 'integer',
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
}
