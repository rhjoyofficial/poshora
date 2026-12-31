<?php

namespace App\Modules\Help;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property bool $from_us
 * @property string|null $by_name
 * @property string|null $body
 * @property string|null $photo
 * @property Carbon $created_at
 * @property Carbon|null $seen_at
 * @property bool $done
 */
class HelpMessage extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = ['from_us', 'by_name', 'body', 'photo'];

    protected $casts = ['from_us' => 'boolean', 'done' => 'boolean', 'seen_at' => 'datetime'];
}
