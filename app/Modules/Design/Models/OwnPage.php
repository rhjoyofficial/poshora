<?php

namespace App\Modules\Design\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * A page of the shop's own words that buyers can open now.
 *
 * @property int $id
 * @property int $position
 * @property string $address
 * @property string $title
 * @property string $text
 * @property bool $foot
 */
final class OwnPage extends Model
{
    use BelongsToShop;

    public $timestamps = false;

    protected $table = 'shop_pages';

    protected $fillable = ['position', 'address', 'title', 'text', 'foot'];

    protected $casts = ['foot' => 'boolean', 'position' => 'integer'];
}
