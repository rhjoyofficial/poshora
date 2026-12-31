<?php

namespace App\Modules\Inbox\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $shop_id
 * @property int $chat_id
 * @property string|null $outside_id
 * @property string|null $once_key
 * @property bool $from_us
 * @property string|null $by_name
 * @property string $kind
 * @property string|null $body
 * @property string|null $photo
 * @property string|null $photo_from
 * @property string $state
 * @property string|null $fault
 * @property bool|null $charged
 * @property Carbon|null $edited_at
 * @property Carbon $created_at
 */
class ChatMessage extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = ['chat_id', 'outside_id', 'once_key', 'from_us', 'by_name', 'kind', 'body', 'photo', 'photo_from', 'state', 'fault', 'charged', 'created_at'];

    protected $casts = ['from_us' => 'boolean', 'charged' => 'boolean', 'edited_at' => 'datetime', 'created_at' => 'datetime'];
}
