<?php

namespace App\Modules\Stock\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * What one hand (a phone, a scanner) has found of one size so far.
 *
 * @property int $id
 * @property int $sheet_id
 * @property int $variant_id
 * @property string $hand
 * @property int $pieces
 * @property int $book
 * @property int $before
 * @property bool $whole
 * @property bool $off
 * @property string|null $typed
 */
class SheetCount extends Model
{
    use BelongsToShop;

    protected $table = 'stock_sheet_counts';

    public const UPDATED_AT = null;

    protected $fillable = ['sheet_id', 'variant_id', 'hand', 'pieces', 'before', 'whole', 'off', 'typed', 'by_name'];

    protected $casts = ['pieces' => 'integer', 'book' => 'integer', 'before' => 'integer', 'whole' => 'boolean', 'off' => 'boolean'];
}
