<?php

namespace App\Modules\Orders\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $customer_id
 * @property string $text
 * @property string|null $by_name
 * @property Carbon $created_at
 */
class CustomerNote extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = ['customer_id', 'text', 'by_name'];
}
