<?php

namespace App\Modules\Stock\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One line in the stock book. Never changed, never deleted.
 *
 * @property int $id
 * @property int $variant_id
 * @property string $kind
 * @property int $change
 * @property int|null $unit_cost
 * @property int|null $seen
 * @property int $left_after
 * @property string|null $note
 * @property string|null $by_name
 * @property Carbon $created_at
 */
class Move extends Model
{
    use BelongsToShop;

    protected $table = 'stock_moves';

    public $timestamps = false;

    protected $fillable = ['variant_id', 'kind', 'change', 'unit_cost', 'seen', 'note', 'ref_type', 'ref_id', 'hold_id', 'by_name'];

    protected $casts = ['change' => 'integer', 'left_after' => 'integer', 'unit_cost' => 'integer', 'created_at' => 'datetime'];
}
