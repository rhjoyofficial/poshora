<?php

namespace App\Modules\Ads;

use App\Modules\Ads\Models\Campaign;
use App\Modules\Orders\Models\Order;
use App\Support\Words;
use Illuminate\Http\Request;

/**
 * Which ad brought a buyer. The seller puts a few words behind the link of the ad; the shop remembers
 * them for a week, in a cookie of its own that says nothing about the buyer. The last ad counts.
 */
final class FromAd
{
    public const COOKIE = 'from_ad';

    public const DAYS = 7;

    /** What stands behind the link, in the words that each of them fills in by itself. */
    public const LINES = [
        'meta' => 'ps=meta&pc={{campaign.id}}&pn={{campaign.name}}',
        'tiktok' => 'ps=tiktok&pc=__CAMPAIGN_ID__&pn=__CAMPAIGN_NAME__',
        'google' => 'ps=google&pc={campaignid}',
    ];

    /** @param array{string, string, string} $sign place, their number, name */
    private function __construct(private readonly array $sign) {}

    public static function inAddress(Request $request): ?self
    {
        if (AdsOnPage::unwanted($request)) {
            return null;
        }
        $say = fn (string $name): string => is_string($request->query($name)) ? Words::cut($request->query($name), 100) : '';

        // An ad that did not fill in its own number comes as "{{campaign.id}}" and says nothing.
        if (isset(self::LINES[$say('ps')]) && preg_match('/^\d{5,30}$/D', $say('pc')) === 1) {
            return new self([$say('ps'), $say('pc'), $say('pn')]);
        }
        $campaign = $say('utm_campaign');

        return $campaign === '' || preg_match('/[{}]|__/', $campaign) === 1 ? null
            : new self(['other', mb_substr(mb_strtolower($say('utm_source').'/'.$campaign), 0, 100), $campaign]);
    }

    public function write(): string
    {
        return rtrim(strtr(base64_encode((string) json_encode($this->sign)), '+/', '-_'), '=');
    }

    public static function inCookie(Request $request): ?self
    {
        $value = $request->cookies->get(self::COOKIE);
        if (! is_string($value) || strlen($value) > 2000) {
            return null;
        }
        $sign = json_decode((string) base64_decode(strtr($value, '-_', '+/'), true), true);
        if (! is_array($sign) || ! array_is_list($sign) || count($sign) !== 3 || array_filter($sign, is_string(...)) !== $sign) {
            return null;
        }
        [$place, $id, $name] = array_map(fn (string $one) => Words::cut($one, 100), $sign);
        $right = isset(self::LINES[$place]) ? preg_match('/^\d{5,30}$/D', $id) === 1 : $place === 'other' && $id !== '';

        return $right ? new self([$place, $id, $name]) : null;
    }

    public function keep(Order $order): void
    {
        [$place, $id, $name] = $this->sign;
        $campaign = Campaign::known($place, $id, $name);
        $campaign === null ?: $order->update(['campaign_id' => $campaign->id]);
    }
}
