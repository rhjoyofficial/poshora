<?php

namespace App\Modules\Payouts\Models;

use App\Modules\Couriers\Enums\CourierName;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One payment of a courier, for many parcels. While it is open only the file is kept and
 * nothing counts. Closed, its lines count and never change; a wrong one is turned round.
 *
 * @property int $id
 * @property string $courier
 * @property string $reference
 * @property string $day
 * @property int $received what really reached the bank or the hand
 * @property 'open'|'closed'|'turned' $state
 * @property string $file_name
 * @property string $file_hash
 * @property list<list<string>>|null $sheet
 * @property Carbon|null $closed_at
 * @property Carbon|null $turned_at
 * @property string|null $turned_why
 * @property string|null $turned_by
 * @property string|null $by_name
 * @property Carbon $created_at
 * @property-read Collection<int, PayoutLine> $lines
 */
class Payout extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = ['courier', 'reference', 'day', 'received', 'state', 'file_name', 'file_hash', 'sheet', 'turned_why', 'turned_by', 'by_name'];

    protected $casts = ['received' => 'integer', 'sheet' => 'array', 'closed_at' => 'datetime', 'turned_at' => 'datetime'];

    /** @return HasMany<PayoutLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(PayoutLine::class)->orderBy('place');
    }

    public function label(): string
    {
        return self::named($this->courier);
    }

    public static function named(string $courier): string
    {
        return CourierName::tryFrom(mb_strtolower($courier))?->label() ?? $courier;
    }
}
