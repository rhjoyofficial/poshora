<?php

namespace App\Modules\Orders\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * A word of the shop's own to sort orders or products by.
 *
 * @property int $id
 * @property string $kind
 * @property string $name
 * @property bool $shown
 */
class Tag extends Model
{
    use BelongsToShop;

    public const MOST = 50;

    public const LONGEST = 30;

    public const UPDATED_AT = null;

    protected $fillable = ['kind', 'name', 'shown'];

    protected $casts = ['shown' => 'boolean'];
}
