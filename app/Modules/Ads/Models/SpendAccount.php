<?php

namespace App\Modules\Ads\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The ad account of the shop, only to read what the ads cost.
 *
 * @property int $id
 * @property string $place
 * @property string $code
 * @property string $secret
 * @property string $key_end
 * @property numeric-string $rate what one dollar costs the shop, with card fee and tax
 * @property 'new'|'ok'|'refused' $state
 * @property Carbon|null $read_at
 */
class SpendAccount extends Model
{
    use BelongsToShop;

    protected $fillable = ['place', 'code', 'secret', 'key_end', 'rate', 'state', 'read_at', 'next_at'];

    protected $hidden = ['secret'];

    protected $casts = ['secret' => 'encrypted', 'read_at' => 'datetime', 'next_at' => 'datetime'];
}
