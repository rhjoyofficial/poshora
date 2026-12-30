<?php

namespace App\Modules\Couriers\Models;

use App\Modules\Couriers\Enums\CourierName;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The shop's own account at a courier.
 *
 * @property int $id
 * @property int $shop_id
 * @property CourierName $courier
 * @property array<string, string> $keys
 * @property string $key_end
 * @property string|null $place
 * @property string|null $place_name
 * @property 'ready'|'refused' $state
 * @property Carbon|null $keys_at
 * @property bool $usual
 * @property string $door_hash
 * @property string $door
 * @property string $door_secret
 * @property Carbon|null $heard_at
 */
class CourierAccount extends Model
{
    use BelongsToShop;

    protected $fillable = ['courier', 'keys', 'key_end', 'place', 'place_name', 'state', 'keys_at', 'usual', 'door_hash', 'door', 'door_secret', 'heard_at'];

    protected $hidden = ['keys', 'door', 'door_hash', 'door_secret'];

    protected $casts = [
        'courier' => CourierName::class, 'keys' => 'encrypted:array', 'door' => 'encrypted', 'door_secret' => 'encrypted',
        'usual' => 'boolean', 'keys_at' => 'datetime', 'heard_at' => 'datetime',
    ];
}
