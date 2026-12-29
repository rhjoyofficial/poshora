<?php

namespace App\Modules\Stock\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * What is there now. Read only: the database changes it when a move or a hold is added.
 *
 * @property int $variant_id
 * @property int $on_hand
 * @property int $held
 * @property numeric-string|null $unit_cost
 * @property bool $counted
 */
class Level extends Model
{
    use BelongsToShop;

    protected $table = 'stock_levels';

    protected $primaryKey = 'variant_id';

    public $incrementing = false;

    public $timestamps = false;

    protected $casts = ['on_hand' => 'integer', 'held' => 'integer', 'counted' => 'boolean'];

    public function free(): int
    {
        return $this->on_hand - $this->held;
    }

    /** Whole poisha, for screens and for order lines. */
    public function cost(): ?int
    {
        return $this->unit_cost === null ? null : (int) bcround($this->unit_cost, 0);
    }
}
