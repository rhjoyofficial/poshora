<?php

namespace App\Modules\Shopfront\Models;

use App\Modules\Design\Design;
use App\Modules\Shopfront\Site;
use App\Support\Tenancy\BelongsToShop;
use Illuminate\Database\Eloquent\Model;

/**
 * How the shop looks and what buyers may see of the seller. One row per shop,
 * made by the database together with the shop.
 *
 * @phpstan-import-type Section from Design
 *
 * @property int $shop_id
 * @property string $look
 * @property string|null $headline
 * @property string|null $intro
 * @property string|null $picture
 * @property int|null $picture_width
 * @property int|null $picture_height
 * @property string|null $phone
 * @property string|null $email
 * @property string|null $address
 * @property string|null $hours
 * @property string|null $licence
 * @property bool $show_phone
 * @property bool $show_email
 * @property bool $show_address
 * @property bool $show_hours
 * @property bool $show_licence
 * @property int|null $delivery_dhaka
 * @property int|null $delivery_outside
 * @property int|null $free_from
 * @property bool $keep_unfinished
 * @property bool $advance_on
 * @property int $advance_under
 * @property int $advance_after
 * @property string|null $bill_foot
 * @property 'nothing'|'delivery'|'sum'|'percent'|'all' $ahead what every buyer is asked for before the parcel leaves
 * @property int|null $ahead_amount poisha for "sum", a whole percent for "percent"
 * @property int $return_days how long after delivery a buyer may ask to give something back; 0 is not at all
 * @property 'placed'|'confirmed' $ads_count_on when an order counts for the ads
 * @property bool $ads_match
 * @property string|null $colour null: the colour of the look
 * @property list<Section> $sections
 * @property list<string> $marks the finer states of an order that this shop uses
 * @property string|null $motto
 * @property string|null $logo
 * @property int|null $logo_width
 * @property int|null $logo_height
 * @property bool $logo_alone the name is in the logo already
 * @property array<string, string> $links place => address
 * @property string|null $map
 * @property Site $site
 * @property bool $sells off: no goods, basket or checkout for buyers
 * @property bool $ask_phone2 whether the checkout asks for a second number
 */
class ShopFront extends Model
{
    use BelongsToShop;

    public const LOOKS = ['loom', 'orchard', 'reading'];

    public const AHEAD = ['nothing', 'delivery', 'sum', 'percent', 'all'];

    public const CONTACTS = ['phone', 'email', 'address', 'hours', 'licence'];

    protected $primaryKey = 'shop_id';

    public $incrementing = false;

    protected $fillable = [
        'look', 'headline', 'intro', 'picture', 'picture_width', 'picture_height',
        'phone', 'email', 'address', 'hours', 'licence',
        'show_phone', 'show_email', 'show_address', 'show_hours', 'show_licence',
        'delivery_dhaka', 'delivery_outside', 'free_from', 'keep_unfinished',
        'advance_on', 'advance_under', 'advance_after', 'ahead', 'ahead_amount', 'bill_foot', 'return_days', 'ads_count_on', 'ads_match', 'colour', 'sections', 'marks', 'ask_phone2',
        'motto', 'logo', 'logo_width', 'logo_height', 'logo_alone', 'links', 'map', 'site', 'sells',
    ];

    protected $casts = [
        'show_phone' => 'boolean', 'show_email' => 'boolean', 'show_address' => 'boolean',
        'show_hours' => 'boolean', 'show_licence' => 'boolean', 'keep_unfinished' => 'boolean',
        'delivery_dhaka' => 'integer', 'delivery_outside' => 'integer', 'free_from' => 'integer',
        'advance_on' => 'boolean', 'advance_under' => 'integer', 'advance_after' => 'integer', 'ahead_amount' => 'integer', 'return_days' => 'integer',
        'ads_match' => 'boolean', 'sections' => 'array',
        'marks' => 'array', 'ask_phone2' => 'boolean', 'logo_alone' => 'boolean', 'links' => 'array', 'logo_width' => 'integer', 'logo_height' => 'integer',
        'site' => Site::class, 'sells' => 'boolean',
    ];

    public static function mine(): self
    {
        return self::query()->firstOrFail();
    }

    /** The only way contacts reach a buyer's page: what is switched on, and nothing else. */
    public function shown(string $contact): ?string
    {
        return in_array($contact, self::CONTACTS, true) && $this->getAttribute("show_$contact") === true
            ? $this->getAttribute($contact)
            : null;
    }

    /** @return array{id: string, kind: 'form', title: string, text: string, ask: list<string>}|null with what visitors can ask for a table or an appointment */
    public function form(): ?array
    {
        foreach ($this->sections as $section) {
            if ($section['kind'] === 'form') {
                return $section;
            }
        }

        return null;
    }

    public function delivers(): bool
    {
        return $this->delivery_dhaka !== null && $this->delivery_outside !== null;
    }
}
