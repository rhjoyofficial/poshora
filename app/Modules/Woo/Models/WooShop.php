<?php

namespace App\Modules\Woo\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The seller's own WooCommerce shop.
 *
 * @property int $id
 * @property int $shop_id
 * @property string $address https, without a stroke at the end
 * @property 'asked'|'came'|'checks'|'on'|'stopped' $state
 * @property 'refused'|'silent'|'gone'|null $fault
 * @property string|null $word_hash
 * @property Carbon|null $word_until
 * @property array{key: string, secret: string}|null $keys
 * @property string $back_hash
 * @property Carbon $back_until
 * @property string $door
 * @property string $door_hash
 * @property string $door_secret
 * @property Carbon|null $heard_at
 */
class WooShop extends Model
{
    use BelongsToShop;

    protected $fillable = ['address', 'state', 'fault', 'word_hash', 'word_until', 'keys', 'back_hash', 'back_until', 'door', 'door_hash', 'door_secret', 'heard_at'];

    protected $hidden = ['word_hash', 'keys', 'back_hash', 'door', 'door_hash', 'door_secret'];

    protected $casts = ['keys' => 'encrypted:array', 'door' => 'encrypted', 'door_secret' => 'encrypted', 'word_until' => 'datetime', 'back_until' => 'datetime', 'heard_at' => 'datetime'];

    public static function mine(): ?self
    {
        return self::query()->first();
    }

    public function doorAddress(): string
    {
        return route('woo.door', ['door' => $this->door]);
    }
}
