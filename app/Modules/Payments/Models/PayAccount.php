<?php

namespace App\Modules\Payments\Models;

use App\Modules\Payments\PayFailed;
use App\Modules\Payments\PayKeys;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The shop's own merchant account. The money goes there and never through us.
 *
 * @property int $id
 * @property int $shop_id
 * @property string $how
 * @property array<string, string>|null $keys
 * @property string $key_end
 * @property 'ready'|'refused' $state
 * @property Carbon|null $old_at
 */
class PayAccount extends Model
{
    use BelongsToShop;

    protected $fillable = ['how', 'keys', 'key_end', 'state', 'old_at'];

    protected $hidden = ['keys'];

    protected $casts = ['keys' => 'encrypted:array', 'old_at' => 'datetime'];

    /** @return Builder<self> */
    public static function current(): Builder
    {
        return self::query()->whereNull('old_at');
    }

    /** The pages stop offering it until somebody puts in good keys. Keys that were changed in the meantime stay as they are. */
    public function turnedAway(PayFailed $e): void
    {
        if ($e->why === 'keys') {
            self::query()->whereKey($this->id)->where('updated_at', $this->getRawOriginal('updated_at'))->update(['state' => 'refused']);
        }
    }

    public function words(): PayKeys
    {
        return PayKeys::from($this->keys ?? []);
    }
}
