<?php

namespace App\Modules\Messages\Models;

use App\Modules\Messages\Enums\News;
use App\Modules\Orders\Models\Order;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $order_id
 * @property News $news
 * @property string $phone
 * @property string $text
 * @property int $parts
 * @property string $state waiting, sending, sent, failed, stopped or unsure (it may have gone)
 * @property Carbon $created_at
 * @property Carbon|null $sent_at
 * @property-read Order $order
 */
class SentMessage extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    /** The states in which the buyer has the news or is about to get it. */
    public const DONE = ['waiting', 'sending', 'sent'];

    /** The states in which it surely cost nothing. */
    public const FREE = ['failed', 'stopped'];

    protected $fillable = ['order_id', 'news', 'text', 'parts'];

    protected $casts = ['news' => News::class, 'parts' => 'integer', 'sent_at' => 'datetime'];

    public function become(string $state): void
    {
        $this->forceFill(['state' => $state, 'sent_at' => $state === 'sent' ? now() : null])->save();
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class)->withoutGlobalScope('bin');
    }
}
