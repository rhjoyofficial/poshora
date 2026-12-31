<?php

namespace App\Modules\Orders\Models;

use App\Modules\Bin\GoesToBin;
use App\Modules\Orders\Enums\Mark;
use App\Modules\Orders\Enums\OrderState;
use App\Support\Tenancy\BelongsToShop;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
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
 * @property Mark|null $mark
 * @property string|null $phone2
 * @property Carbon|null $binned_at
 * @property array<int, int>|null $came_back variant id => pieces that the buyer gave back at the door
 * @property int|null $campaign_id
 * @property int|null $chat_id
 * @property int|null $took what the rider took, when only a part stayed
 * @property int $untaken
 * @property-read string|null $address_key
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
 * @property-read Collection<int, Tag> $tags
 * @property-read FollowUp|null $followUp
 */
class Order extends Model
{
    use BelongsToShop, GoesToBin;

    protected $fillable = [
        'token', 'once_key', 'customer_id', 'name', 'phone', 'address', 'area', 'note',
        'subtotal', 'discount', 'delivery', 'total', 'coupon_id', 'coupon_code', 'source', 'landing_page_id',
        'lowered', 'asked_advance', 'state', 'mark', 'phone2', 'came_back', 'took', 'campaign_id', 'chat_id',
    ];

    protected $casts = [
        'number' => 'integer', 'subtotal' => 'integer', 'discount' => 'integer',
        'delivery' => 'integer', 'total' => 'integer', 'lowered' => 'integer', 'asked_advance' => 'integer',
        'paid' => 'integer', 'version' => 'integer', 'state' => OrderState::class, 'mark' => Mark::class,
        'came_back' => 'array', 'took' => 'integer', 'untaken' => 'integer',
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

    /** @return BelongsToMany<Tag, $this> */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'order_tags')->withPivotValue('shop_id', app(Tenant::class)->requireShopId())->orderByRaw('lower(tags.name)');
    }

    /** @return HasOne<FollowUp, $this> */
    public function followUp(): HasOne
    {
        return $this->hasOne(FollowUp::class);
    }

    /** @return array<int, int> variant id => pieces */
    public function pieces(): array
    {
        return $this->lines->pluck('quantity', 'variant_id')->map(fn ($pieces) => (int) $pieces)->all();
    }

    /** @return array<int, int> variant id => pieces that are with the buyer, or were */
    public function kept(): array
    {
        $kept = [];
        foreach ($this->pieces() as $id => $pieces) {
            $kept[$id] = $pieces - ($this->came_back[$id] ?? 0);
        }

        return $kept;
    }

    /** @return array<int, int> variant id => pieces that somebody of the shop has to look at */
    public function returned(): array
    {
        return $this->state === OrderState::Returned ? $this->pieces() : $this->came_back ?? [];
    }

    /**
     * What the buyer has to pay when these pieces do not stay: their share of what was agreed for the
     * goods, and the delivery. In whole taka.
     *
     * @param  array<int, int>  $back
     */
    public function dueWithout(array $back): int
    {
        $kept = $this->lines->sum(fn (OrderLine $line) => $line->price * ($line->quantity - ($back[$line->variant_id] ?? 0)));

        return $this->subtotal === 0 ? $this->delivery : (int) round(($this->subtotal - $this->discount - $this->lowered) * $kept / $this->subtotal / 100) * 100 + $this->delivery;
    }

    /** What is still to be taken at the door. */
    public function toCollect(): int
    {
        return $this->total - $this->paid;
    }
}
