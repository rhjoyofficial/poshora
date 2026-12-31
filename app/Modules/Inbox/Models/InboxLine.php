<?php

namespace App\Modules\Inbox\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A Facebook page or a WhatsApp number of the shop.
 *
 * @property int $id
 * @property int $shop_id
 * @property 'messenger'|'whatsapp' $place
 * @property string $outside_id
 * @property string $name
 * @property string $secret
 * @property 'ok'|'refused' $state
 * @property bool $paid_ok
 * @property Carbon|null $heard_at
 */
class InboxLine extends Model
{
    use BelongsToShop;

    protected $fillable = ['place', 'outside_id', 'name', 'secret', 'state', 'paid_ok', 'heard_at'];

    protected $hidden = ['secret'];

    protected $casts = ['secret' => 'encrypted', 'paid_ok' => 'boolean', 'heard_at' => 'datetime'];
}
