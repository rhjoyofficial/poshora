<?php

namespace App\Modules\Ads\Models;

use App\Modules\Ads\Enums\AdPlace;
use App\Modules\Orders\Models\Order;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One order that an ad account has to hear about.
 *
 * @property int $id
 * @property int $order_id
 * @property AdPlace $place
 * @property bool $wait_confirm
 * @property string $state waiting, sending, sent, failed or late
 * @property int $tries
 * @property array<string, string>|null $visit what the browser said at the checkout; gone once it is sent
 * @property Carbon $created_at
 * @property-read Order $order
 */
class AdEvent extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = ['order_id', 'place', 'wait_confirm', 'visit'];

    protected $casts = ['place' => AdPlace::class, 'wait_confirm' => 'boolean', 'visit' => 'encrypted:array', 'tries' => 'integer'];

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class)->withoutGlobalScope('bin');
    }

    public function done(string $state): void
    {
        $this->forceFill(['state' => $state, 'visit' => null])->save();
    }

    public function again(): void
    {
        // 2, 4, 8 minutes and so on, at most half a day.
        $this->forceFill(['state' => 'waiting', 'try_at' => now()->addMinutes(min(720, 2 ** min(10, $this->tries)))])->save();
    }
}
