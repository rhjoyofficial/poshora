<?php

namespace App\Modules\Returns\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $order_id
 * @property int|null $request_id set when the buyer sent it, empty when the shop took it
 * @property string $name of the file, never shown to anybody
 * @property Carbon $created_at
 */
class ReturnPhoto extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = ['order_id', 'request_id', 'name'];
}
