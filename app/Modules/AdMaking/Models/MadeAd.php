<?php

namespace App\Modules\AdMaking\Models;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Shopfront\Models\ShopPicture;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An ad from the first idea until it stands, switched off, in the ad account of the seller.
 *
 * @phpstan-type Frozen array{account: string, campaign: array<string, mixed>, set: array<string, mixed>, creative: array<string, mixed>, ad: array<string, mixed>}
 *
 * @property int $id
 * @property int $shop_id
 * @property int|null $turn_id
 * @property string $by_name
 * @property int $product_id
 * @property int|null $picture_id
 * @property string|null $text
 * @property int|null $day_amount poisha
 * @property int|null $days
 * @property string $place
 * @property int $age_from
 * @property int $age_to
 * @property 'draft'|'asked'|'made'|'failed' $state
 * @property 'keys'|'refused'|'away'|'picture'|'stopped'|null $why
 * @property Frozen|null $frozen
 * @property string|null $once_key
 * @property string|null $campaign_no
 * @property string|null $set_no
 * @property string|null $picture_no
 * @property string|null $creative_no
 * @property string|null $ad_no
 * @property bool $was_on
 * @property bool $differs
 * @property bool $seen_off
 * @property 'off'|'on'|null $told
 * @property int $told_times
 * @property Carbon|null $look_at
 * @property int $tries
 * @property Carbon|null $next_at
 * @property Carbon|null $asked_at
 * @property Carbon|null $ended_at
 * @property Carbon $created_at
 * @property-read Product $product
 * @property-read ShopPicture|null $picture
 */
final class MadeAd extends Model
{
    use BelongsToShop;

    public const UPDATED_AT = null;

    protected $fillable = ['turn_id', 'by_name', 'product_id', 'picture_id', 'text', 'day_amount', 'days', 'place', 'age_from', 'age_to', 'state', 'why', 'frozen', 'once_key', 'campaign_no', 'set_no', 'picture_no', 'creative_no', 'ad_no', 'was_on', 'differs', 'seen_off', 'told', 'told_times', 'look_at', 'tries', 'next_at', 'asked_at', 'ended_at'];

    protected $hidden = ['frozen', 'once_key'];

    protected $casts = [
        'day_amount' => 'integer', 'days' => 'integer', 'age_from' => 'integer', 'age_to' => 'integer', 'frozen' => 'array', 'was_on' => 'boolean', 'differs' => 'boolean', 'seen_off' => 'boolean', 'look_at' => 'datetime', 'told_times' => 'integer', 'tries' => 'integer',
        'next_at' => 'datetime', 'asked_at' => 'datetime', 'ended_at' => 'datetime', 'created_at' => 'datetime',
    ];

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withoutGlobalScope('bin');
    }

    /** @return BelongsTo<ShopPicture, $this> */
    public function picture(): BelongsTo
    {
        return $this->belongsTo(ShopPicture::class);
    }
}
