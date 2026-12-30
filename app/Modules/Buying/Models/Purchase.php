<?php

namespace App\Modules\Buying\Models;

use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Goods that came in. Never edited: a wrong one is undone and written again.
 *
 * @property int $id
 * @property int|null $supplier_id none when it was paid at once in the market
 * @property string $day
 * @property int $goods
 * @property int $transport
 * @property int $paid at the moment of buying; later payments stand with the supplier
 * @property string|null $how
 * @property string|null $bill
 * @property string|null $note
 * @property string|null $by_name
 * @property Carbon $created_at
 * @property Carbon|null $undone_at
 * @property string|null $undone_why
 * @property string|null $undone_by
 * @property-read Supplier|null $supplier
 * @property-read Collection<int, PurchaseLine> $lines
 */
class Purchase extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = ['once_key', 'supplier_id', 'day', 'goods', 'transport', 'paid', 'how', 'bill', 'note', 'by_name', 'undone_at', 'undone_why', 'undone_by'];

    protected $casts = ['supplier_id' => 'integer', 'goods' => 'integer', 'transport' => 'integer', 'paid' => 'integer', 'undone_at' => 'datetime'];

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return HasMany<PurchaseLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseLine::class)->orderBy('id');
    }

    public function total(): int
    {
        return $this->goods + $this->transport;
    }
}
