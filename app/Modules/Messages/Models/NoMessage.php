<?php

namespace App\Modules\Messages\Models;

use App\Support\Tenancy\BelongsToShop;
use App\Support\Tenancy\Tenant;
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

    public static function stop(string $phone, string $by): void
    {
        self::query()->insertOrIgnore([['shop_id' => app(Tenant::class)->requireShopId(), 'phone' => $phone, 'by' => $by]]);
    }
}
