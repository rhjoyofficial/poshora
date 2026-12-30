<?php

namespace App\Modules\Returns\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What a person found in a parcel that came back, for one size. Written once.
 *
 * @property int $id
 * @property int $order_id
 * @property int $variant_id
 * @property int $good back on the shelf
 * @property int $damaged came back and can not be sold
 * @property int $missing was not in the parcel
 * @property int $wrong something else was in the parcel
 * @property string|null $note
 * @property string|null $by_name
 * @property Carbon $created_at
 */
class ReturnCheck extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = ['order_id', 'variant_id', 'good', 'damaged', 'missing', 'wrong', 'note', 'by_name'];

    protected $casts = ['good' => 'integer', 'damaged' => 'integer', 'missing' => 'integer', 'wrong' => 'integer'];
}
