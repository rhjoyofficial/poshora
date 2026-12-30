<?php

namespace App\Modules\Couriers\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * A knock from a courier, kept so that the same one twice counts once. It holds no buyer data.
 *
 * @property int $id
 * @property int $account_id
 * @property string $key
 * @property string|null $about
 * @property string|null $said
 * @property bool $known
 */
class CourierMessage extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = ['account_id', 'key', 'about', 'said', 'known'];

    protected $casts = ['known' => 'boolean'];
}
