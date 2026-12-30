<?php

namespace App\Modules\Design\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * One change of the credits. Nothing here is ever changed or taken out.
 *
 * @property int $id
 * @property int|null $turn_id
 * @property 'start'|'held'|'back' $kind
 * @property int $amount
 */
final class CreditMove extends Model
{
    use BelongsToShop;

    public $timestamps = false;

    protected $fillable = ['turn_id', 'kind', 'amount'];

    protected $casts = ['amount' => 'integer'];
}
