<?php

namespace App\Modules\AdMaking;

use App\Modules\AdMaking\Models\MadeAd;
use App\Modules\AdMaking\Models\MakerAccount;
use App\Modules\Ads\FromAd;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Models\Shop;
use App\Support\Hosts;
use App\Support\Words;
use Illuminate\Support\Carbon;

/**
 * The bounds of an ad, and the words in which it is sent.
 *
 * @phpstan-import-type Frozen from MadeAd
 */
final class Making
{
    /** Poisha a day. */
    public const LEAST = 20_000;

    public const MOST = 500_000;

    public const DAYS = 30;

    public const TEXT = 500;

    /** So many drafts of one shop at once. */
    public const DRAFTS = 30;

    /** So many ads of one shop within 24 hours. */
    public const A_DAY = 10;

    /** Hours that may pass between the button and the last part. They ask for at least one whole day between making and end. */
    private const SPARE = 2;

    /** What they would change or add by themselves. An ad shows what the seller has seen, and nothing else. */
    private const NOT_BY_THEM = [
        'adapt_to_placement', 'add_text_overlay', 'creative_stickers', 'description_automation', 'enhance_cta', 'image_animation', 'image_background_gen', 'image_brightness_and_contrast', 'image_templates',
        'image_text_translation', 'image_touchups', 'image_uncrop', 'inline_comment', 'media_type_automation', 'pac_relaxation', 'product_extensions', 'reveal_details_over_time', 'text_optimizations', 'text_translation',
    ];

    /** Whether buyers can open the page to which an ad of this product leads. */
    public static function isShown(Shop $shop, Product $product): bool
    {
        return Shop::query()->whereKey($shop->id)->value('status') === 'live' && ShopFront::mine()->sells
            && $product->status === 'live' && $product->binned_at === null && $product->variants()->exists();
    }

    public static function isOffered(): bool
    {
        return config('poshora.ads.make') === 'real' || (config('poshora.ads.make') === 'practice' && ! app()->isProduction());
    }

    /**
     * Everything is switched off in here, each part for itself.
     *
     * @return Frozen
     */
    public static function freeze(MadeAd $ad, MakerAccount $account, Shop $shop, Carbon $now): array
    {
        $name = trim(Words::cut($ad->product->name, 80))." (Poshora $ad->id)";
        $link = Hosts::url($shop->address(), "/product/$ad->product_id");

        return [
            'account' => $account->code,
            'campaign' => [
                'name' => $name, 'objective' => 'OUTCOME_TRAFFIC', 'buying_type' => 'AUCTION', 'status' => 'PAUSED', 'special_ad_categories' => [], 'is_adset_budget_sharing_enabled' => false,
            ],
            'set' => [
                'name' => $name, 'status' => 'PAUSED', 'daily_budget' => $account->inTheirMoney((int) $ad->day_amount), 'end_time' => $now->copy()->addDays((int) $ad->days)->addHours(self::SPARE)->utc()->format('Y-m-d\TH:i:sO'),
                'billing_event' => 'IMPRESSIONS', 'optimization_goal' => 'LINK_CLICKS', 'bid_strategy' => 'LOWEST_COST_WITHOUT_CAP', 'destination_type' => 'WEBSITE',
                'targeting' => [
                    'geo_locations' => (Place::tryFrom($ad->place) ?? Place::All)->geo(), 'age_min' => $ad->age_from, 'age_max' => $ad->age_to,
                    'publisher_platforms' => ['facebook', 'instagram'], 'targeting_automation' => ['advantage_audience' => 0],
                ],
            ],
            'creative' => [
                'name' => $name, 'url_tags' => FromAd::LINES['meta'],
                'object_story_spec' => ['page_id' => (string) $account->page_id, 'link_data' => [
                    'link' => $link, 'message' => (string) $ad->text, 'name' => trim(Words::cut($ad->product->name, 80)), 'call_to_action' => ['type' => 'SHOP_NOW', 'value' => ['link' => $link]],
                ]],
                'degrees_of_freedom_spec' => ['creative_features_spec' => array_fill_keys(self::NOT_BY_THEM, ['enroll_status' => 'OPT_OUT'])],
            ],
            'ad' => ['name' => $name, 'status' => 'PAUSED'],
        ];
    }
}
