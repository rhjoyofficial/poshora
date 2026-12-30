<?php

namespace App\Modules\Returns\Models;

use App\Modules\Orders\Models\Order;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A buyer asks to give something back or to change it. The shop answers once.
 *
 * @property int $id
 * @property int $order_id
 * @property 'return'|'exchange' $kind
 * @property string $reason
 * @property string|null $words
 * @property array<int, int> $pieces how many of which size
 * @property 'open'|'yes'|'no' $state
 * @property string|null $answer
 * @property string|null $by_name
 * @property Carbon|null $answered_at
 * @property Carbon $created_at
 * @property-read Order $order
 * @property-read Collection<int, ReturnPhoto> $photos
 */
class ReturnRequest extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    public const KINDS = ['return', 'exchange'];

    public const REASONS = ['damaged', 'wrong', 'fit', 'not_as_shown', 'other'];

    protected $fillable = ['order_id', 'kind', 'reason', 'words', 'pieces', 'state', 'answer', 'by_name'];

    protected $attributes = ['state' => 'open'];

    protected $casts = ['pieces' => 'array', 'answered_at' => 'datetime'];

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return HasMany<ReturnPhoto, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(ReturnPhoto::class, 'request_id')->orderBy('id');
    }
}
