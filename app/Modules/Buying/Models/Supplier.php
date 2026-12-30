<?php

namespace App\Modules\Buying\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * Somebody the shop buys from.
 *
 * @property int $id
 * @property string $name
 * @property string|null $phone
 * @property string|null $note
 * @property int $due what the shop owes; under zero when it has paid too much
 */
class Supplier extends Model
{
    use BelongsToShop;

    protected $fillable = ['name', 'phone', 'note'];

    protected $casts = ['due' => 'integer'];
}
