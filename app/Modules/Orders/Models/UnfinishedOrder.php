<?php

namespace App\Modules\Orders\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * A checkout that was left. The buyer was told above the phone field.
 *
 * @property int $id
 * @property string $once_key
 * @property string $phone
 * @property string|null $name
 * @property string|null $address
 * @property array<int, int> $basket
 */
class UnfinishedOrder extends Model
{
    use BelongsToShop;

    protected $fillable = ['once_key', 'phone', 'name', 'address', 'basket'];

    protected $casts = ['basket' => 'array'];
}
