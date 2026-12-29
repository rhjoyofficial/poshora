<?php

namespace App\Modules\Orders\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * One row for each phone number in a shop.
 *
 * @property int $id
 * @property string $phone
 * @property string $name
 */
class Customer extends Model
{
    use BelongsToShop;

    protected $fillable = ['phone', 'name'];
}
