<?php

namespace App\Modules\Buying\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One line in the book of a supplier. The database keeps the sum on the supplier.
 *
 * @property int $id
 * @property int $supplier_id
 * @property 'opening'|'corrected'|'purchase'|'payment'|'sent_back'|'undo' $kind
 * @property int $amount over zero when the shop owes more
 * @property int|null $purchase_id
 * @property string $day
 * @property string|null $how
 * @property string|null $note
 * @property int $due_after
 * @property string|null $by_name
 * @property Carbon $created_at
 */
class SupplierMove extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = ['supplier_id', 'once_key', 'kind', 'amount', 'purchase_id', 'day', 'how', 'note', 'by_name'];

    protected $casts = ['amount' => 'integer', 'due_after' => 'integer', 'purchase_id' => 'integer'];
}
