<?php

namespace App\Modules\Inbox\Models;

use App\Modules\Ads\FromAd;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The talk with one buyer on one line. What stands under "last" is written by the database.
 *
 * @property int $id
 * @property int $shop_id
 * @property int $line_id
 * @property string $person
 * @property string|null $name
 * @property string|null $phone
 * @property string|null $ad_id
 * @property Carbon|null $ad_at
 * @property int|null $campaign_id
 * @property int $unread
 * @property Carbon|null $last_in
 * @property Carbon $last_at
 * @property string|null $last_text
 * @property string|null $last_kind
 * @property bool $last_from_us
 * @property-read InboxLine $line
 */
class Chat extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    /** Both of them let a shop answer for one day after the last word of the buyer. */
    public const OPEN_HOURS = 24;

    protected $fillable = ['line_id', 'person', 'name', 'phone', 'ad_id', 'ad_at', 'campaign_id', 'unread'];

    protected $casts = ['last_in' => 'datetime', 'last_at' => 'datetime', 'ad_at' => 'datetime', 'last_from_us' => 'boolean', 'unread' => 'integer'];

    /** @return BelongsTo<InboxLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(InboxLine::class, 'line_id');
    }

    /** An order counts for the campaign as long as one that is placed on the shop page does. */
    public function campaignNow(): ?int
    {
        return $this->ad_at?->isAfter(now()->subDays(FromAd::DAYS)) === true ? $this->campaign_id : null;
    }

    public function openUntil(): ?Carbon
    {
        $end = $this->last_in?->copy()->addHours(self::OPEN_HOURS);

        return $end?->isFuture() === true ? $end : null;
    }
}
