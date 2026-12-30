<?php

namespace App\Modules\Orders\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $code
 * @property string $kind
 * @property int $value
 * @property int $least_total
 * @property int|null $use_limit
 * @property int $used
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property bool $active
 */
class Coupon extends Model
{
    use BelongsToShop;

    protected $fillable = ['code', 'kind', 'value', 'least_total', 'use_limit', 'starts_at', 'ends_at', 'active'];

    protected $casts = [
        'value' => 'integer', 'least_total' => 'integer', 'use_limit' => 'integer', 'used' => 'integer',
        'starts_at' => 'datetime', 'ends_at' => 'datetime', 'active' => 'boolean',
    ];

    /**
     * Usable at this moment.
     *
     * @param  Builder<self>  $query
     */
    public function scopeUsable(Builder $query): void
    {
        $query->where('active', true)
            ->whereRaw('(starts_at is null or starts_at <= now())')
            ->whereRaw('(ends_at is null or ends_at > now())')
            ->whereRaw('(use_limit is null or used < use_limit)');
    }

    /** The same rules as above, for the list the seller sees. */
    public function state(): string
    {
        return match (true) {
            ! $this->active => 'off',
            $this->ends_at !== null && $this->ends_at->isPast() => 'over',
            $this->use_limit !== null && $this->used >= $this->use_limit => 'used_up',
            $this->starts_at !== null && $this->starts_at->isFuture() => 'later',
            default => 'on',
        };
    }

    /** What it takes off, in poisha. A percent is cut to whole taka, as the rider takes cash. */
    public function takesOff(int $subtotal): int
    {
        return $this->kind === 'percent'
            ? intdiv($subtotal * $this->value, 10_000) * 100
            : min($this->value, $subtotal);
    }
}
