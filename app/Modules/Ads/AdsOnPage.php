<?php

namespace App\Modules\Ads;

use App\Modules\Ads\Enums\AdPlace;
use App\Modules\Ads\Models\AdAccount;
use App\Support\Hosts;
use Illuminate\Http\Request;

/**
 * What a buyer's page needs to count for the shop's ads.
 *
 * No program of an ad company runs where a buyer types a phone or an address, nor
 * on the private page of an order.
 */
final class AdsOnPage
{
    /** The only pages that count. A new page is not one of them until somebody has thought about it. */
    public const PAGES = ['home', 'products', 'product', 'landing', 'basket', 'thanks'];

    /** The page rules read it from the request. */
    public const NOTE = 'ads';

    /** Which TikTok ad was tapped. Their own program does not keep it for our server. */
    public const CLICK = 'ttclid';

    public const CLICK_SHAPE = '/^[\w.-]{10,500}$/D';

    /** @param array<string, string> $codes place => number */
    private function __construct(public readonly array $codes) {}

    public static function for(Request $request): ?self
    {
        if (self::unwanted($request)) {
            return null;
        }

        $codes = AdAccount::query()->orderBy('id')->toBase()->pluck('code', 'place')->all();
        // Tag Manager can run anything its owner puts there. On our own names it would
        // stand beside other shops, so it works only on the shop's own domain.
        if (Hosts::isOurs($request->getHost())) {
            unset($codes[AdPlace::Google->value]);
        }

        return $codes === [] ? null : new self($codes);
    }

    /** The browser says for its owner: do not pass on what I do here. */
    public static function unwanted(Request $request): bool
    {
        return $request->headers->get('Sec-GPC') === '1';
    }

    /** The line at the foot of the shop that tells buyers about it. */
    public function told(bool $match): string
    {
        $names = implode(', ', array_map(fn (string $place) => $place === AdPlace::Google->value ? 'Google' : AdPlace::from($place)->label(), array_keys($this->codes)));

        return __('shopfront.ads_told', ['names' => $names]).($match ? ' '.__('shopfront.ads_told_match') : '');
    }

    public function has(AdPlace $place): bool
    {
        return isset($this->codes[$place->value]);
    }

    /** @return array<string, list<string>> what each rule of the page has to let through as well */
    public function rules(string $nonce): array
    {
        /** @var array<string, list<string>> $rules */
        $rules = [];
        /** @param array<string, list<string>> $more */
        $add = function (array $more) use (&$rules): void {
            foreach ($more as $rule => $from) {
                $rules[$rule] = array_values([...$rules[$rule] ?? [], ...$from]);
            }
        };

        if ($this->has(AdPlace::Meta)) {
            $add(['script-src' => ['https://connect.facebook.net'], 'img-src' => ['https://www.facebook.com'], 'connect-src' => ['https://www.facebook.com', 'https://connect.facebook.net']]);
        }
        if ($this->has(AdPlace::Tiktok)) {
            $tiktok = ['https://analytics.tiktok.com', 'https://analytics-ipv6.tiktokw.us'];
            $add(['script-src' => $tiktok, 'img-src' => $tiktok, 'connect-src' => $tiktok]);
        }
        if ($this->has(AdPlace::Google)) {
            // What Tag Manager starts may start more. Everything else in the page still may not.
            $add([
                'script-src' => ["'nonce-$nonce'", "'strict-dynamic'", 'https://www.googletagmanager.com'], 'img-src' => ['https:', 'data:'], 'connect-src' => ['https:'],
                'frame-src' => ['https:'], 'style-src' => ['https://www.googletagmanager.com', 'https://fonts.googleapis.com'], 'font-src' => ['https://fonts.gstatic.com'],
            ]);
        }

        return $rules;
    }
}
