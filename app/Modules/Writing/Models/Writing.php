<?php

namespace App\Modules\Writing\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * That something was written, for the count of the day and the costs. The text is not kept.
 *
 * @property int $id
 * @property 'product'|'shop'|'design' $kind
 * @property 'asked'|'done'|'failed' $state
 * @property int $read
 * @property int $wrote
 */
final class Writing extends Model
{
    use BelongsToShop;

    public $timestamps = false;

    protected $fillable = ['user_id', 'kind', 'state', 'read', 'wrote'];
}
