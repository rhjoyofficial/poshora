<?php

namespace App\Modules\Orders\Models;

use App\Modules\Orders\Buyer;
use App\Support\Tenancy\BelongsToShop;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One row for each phone number in a shop.
 *
 * @property int $id
 * @property string $phone
 * @property string $name
 */
class Customer extends Model
{
    use BelongsToShop;

    protected $fillable = ['phone', 'name'];

    /** @return HasMany<CustomerNote, $this> */
    public function notes(): HasMany
    {
        return $this->hasMany(CustomerNote::class)->orderByDesc('id');
    }

    /** One row per phone. The newest name wins. */
    public static function keep(Buyer $buyer): int
    {
        self::query()->upsert(
            [['shop_id' => app(Tenant::class)->requireShopId(), 'phone' => $buyer->phone, 'name' => $buyer->name]],
            ['shop_id', 'phone'], ['name', 'updated_at'],
        );

        return (int) self::query()->where('phone', $buyer->phone)->value('id');
    }
}
