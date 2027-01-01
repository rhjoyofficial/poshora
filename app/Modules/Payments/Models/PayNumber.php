<?php

namespace App\Modules\Payments\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A number or an account of the seller, to which buyers send money by themselves.
 *
 * @property int $id
 * @property value-of<PayNumber::WAYS> $how
 * @property 'personal'|'agent'|'merchant'|null $kind what the buyer has to choose in the app; null for a bank
 * @property string $number
 * @property string|null $holder
 * @property string|null $bank
 * @property string|null $branch
 * @property string|null $routing
 * @property int $charge hundredths of a percent, on top of the sum
 * @property bool $is_on
 */
class PayNumber extends Model
{
    use BelongsToShop;

    public const WAYS = ['bkash', 'nagad', 'rocket', 'upay', 'cellfin', 'bank'];

    public const KINDS = ['personal', 'agent', 'merchant'];

    /** The most that may be put on top: 5 percent, as in the database. */
    public const MOST_CHARGE = 500;

    protected $fillable = ['how', 'kind', 'number', 'holder', 'bank', 'branch', 'routing', 'charge', 'is_on'];

    protected $casts = ['charge' => 'integer', 'is_on' => 'boolean'];

    /** @return Builder<self> */
    public static function open(): Builder
    {
        return self::query()->where('is_on', true)->orderByRaw("array_position(array['bkash','nagad','rocket','upay','cellfin','bank'], how::text)");
    }

    /** What the sending costs, up to a whole taka: nobody can send a few poisha. */
    public function chargeOn(int $amount): int
    {
        return $this->charge === 0 ? 0 : intdiv($amount * $this->charge + 999_999, 1_000_000) * 100;
    }
}
