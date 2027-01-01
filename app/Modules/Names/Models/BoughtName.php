<?php

namespace App\Modules\Names\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A name that the shop buys from us. What it becomes is written by the database alone.
 *
 * @property int $id
 * @property int $shop_id
 * @property string $name
 * @property 'asked'|'waiting'|'ours'|'no'|'gone' $state
 * @property string|null $why
 * @property array<string, string|null> $holder
 * @property int $bill_id
 * @property int|null $renew_bill_id
 * @property Carbon|null $until_day
 * @property int $tries
 * @property Carbon|null $paid_at
 * @property Carbon|null $bought_at
 * @property Carbon|null $pointed_at
 * @property Carbon|null $next_try_at
 * @property int|null $told
 * @property Carbon|null $code_at
 */
class BoughtName extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    /** So many days before the end a new year can be paid, and so many after it. The same numbers stand in name_can_be_paid(). */
    public const RENEW_BEFORE = 90;

    public const RENEW_AFTER = 25;

    /** Everywhere in the world a new name stays so many days with the company that sold it. */
    public const STAYS = 60;

    protected $fillable = ['holder', 'bill_id', 'tries', 'pointed_at', 'next_try_at', 'told', 'code_at'];

    protected $hidden = ['holder'];

    protected $casts = [
        'holder' => 'array', 'tries' => 'integer', 'told' => 'integer', 'until_day' => 'date', 'paid_at' => 'datetime', 'bought_at' => 'datetime',
        'pointed_at' => 'datetime', 'next_try_at' => 'datetime', 'code_at' => 'datetime',
    ];

    /** @return Builder<self> the one that this shop has, or is about to get */
    public static function mine(): Builder
    {
        return self::query()->whereIn('state', ['waiting', 'ours']);
    }

    /** From this day on it can be with another company. */
    public function movesFrom(): ?Carbon
    {
        return $this->bought_at?->copy()->addDays(self::STAYS);
    }

    /** Paid more than a day ago, and the seller of names has still said nothing that is sure. */
    public function isLate(): bool
    {
        return ($this->state === 'waiting' || $this->renew_bill_id !== null) && $this->paid_at?->lt(now()->subDay()) === true;
    }

    public function canRenew(): bool
    {
        $left = $this->until_day === null ? null : (int) now('Asia/Dhaka')->startOfDay()->diffInDays($this->until_day->copy()->shiftTimezone('Asia/Dhaka'));

        return $this->state === 'ours' && $this->renew_bill_id === null && $left !== null && $left <= self::RENEW_BEFORE && $left >= -self::RENEW_AFTER;
    }
}
