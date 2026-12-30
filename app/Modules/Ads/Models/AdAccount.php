<?php

namespace App\Modules\Ads\Models;

use App\Modules\Ads\Enums\AdPlace;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The shop's own pixel or container.
 *
 * @property int $id
 * @property AdPlace $place
 * @property string $code
 * @property string|null $secret
 * @property string|null $key_end
 * @property 'new'|'ok'|'refused' $state what came of the last order we told them
 * @property Carbon|null $heard_at
 */
class AdAccount extends Model
{
    use BelongsToShop;

    protected $fillable = ['place', 'code', 'secret', 'key_end', 'state', 'heard_at'];

    protected $hidden = ['secret'];

    protected $casts = ['place' => AdPlace::class, 'secret' => 'encrypted', 'heard_at' => 'datetime'];
}
