<?php

namespace App\Modules\Design\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $sign
 * @property string $html
 * @property string $css
 * @property string $script
 */
final class Tool extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $table = 'design_tools';

    protected $fillable = ['sign', 'html', 'css', 'script'];
}
