<?php

namespace App\Modules\Messages\Models;

use App\Support\Tenancy\BelongsToShop;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A phone that wants no SMS from this shop.
 *
 * @property int $id
 * @property string $phone
 * @property string $by buyer or shop
 * @property Carbon $created_at
 */
class NoMessage extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = ['phone', 'by'];

    /**
     * How long a buyer can take their own "no" back on the page of the order. The shop
     * knows the address of that page too, so later it needs more than the address.
     */
    public const UNDO_MINUTES = 60;

    /** @return Builder<self> */
    public static function justSaid(string $phone): Builder
    {
        return self::query()->where('phone', $phone)->where('by', 'buyer')->where('created_at', '>', now()->subMinutes(self::UNDO_MINUTES));
    }

    /** The "no" of the buyer stands above that of the shop, which the shop may take back. */
    public static function stop(string $phone, string $by): void
    {
        if ($by === 'buyer') {
            self::query()->where('phone', $phone)->where('by', 'shop')->delete();
        }
        self::query()->insertOrIgnore([['shop_id' => app(Tenant::class)->requireShopId(), 'phone' => $phone, 'by' => $by]]);
    }
}
