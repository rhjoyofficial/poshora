<?php

namespace App\Modules\Shopfront\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A picture that was put in for the looks of the shop.
 *
 * @property int $id
 * @property string $path
 * @property int $width
 * @property int $height
 * @property Carbon $created_at
 */
final class ShopPicture extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = ['path', 'width', 'height'];

    protected $casts = ['width' => 'integer', 'height' => 'integer', 'created_at' => 'datetime'];
}
