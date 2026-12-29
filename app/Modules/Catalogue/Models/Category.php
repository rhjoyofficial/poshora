<?php

namespace App\Modules\Catalogue\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $name
 */
class Category extends Model
{
    use BelongsToShop;

    protected $fillable = ['name', 'position'];
}
