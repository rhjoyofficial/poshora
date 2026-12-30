<?php

namespace App\Modules\Payouts\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * Which heading of a courier's file holds what, as a person of this shop has said.
 *
 * @property string $courier
 * @property array<string, string> $columns
 */
class PayoutColumns extends Model
{
    use BelongsToShop;

    protected $fillable = ['courier', 'columns'];

    protected $casts = ['columns' => 'array'];
}
