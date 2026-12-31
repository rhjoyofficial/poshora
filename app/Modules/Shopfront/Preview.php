<?php

namespace App\Modules\Shopfront;

use App\Modules\Shops\Models\Shop;
use App\Support\Hosts;
use Illuminate\Http\Request;

/**
 * Lets the people of a shop see it in another way than buyers do now. The admin signs a
 * pass for one shop and one thing to see: a look, a draft or an older design. The shop's
 * own address keeps it in a cookie, or shows it once inside a frame of the admin. No
 * admin cookie ever reaches a shop page.
 */
final class Preview
{
    public const COOKIE = 'preview';

    /** Set on a request whose answer may stand in a frame of the admin. */
    public const FRAME = 'frame';

    /** The design as it is for buyers now, also when the shop is not open. */
    public const LIVE = 'live';

    private const SHOWS = '/^(?:loom|orchard|reading|live|(?:draft|version)-[1-9][0-9]{0,17})$/D';

    /** How long a pass is good for, in seconds. */
    private const LASTS = ['preview' => 3600, self::FRAME => 600];

    /** @param string|null $offer an advert page to begin with, instead of the first page */
    public static function link(Shop $shop, string $shows, ?string $offer = null): string
    {
        return Hosts::url($shop->address(), '/preview?pass='.self::pass($shop, 'preview', $shows).($offer === null ? '' : '&offer='.rawurlencode($offer)));
    }

    /** @param string|null $page an own page of the shop, instead of the first page */
    public static function frame(Shop $shop, string $shows, ?string $page = null): string
    {
        return Hosts::url($shop->address(), '/draft/'.self::pass($shop, self::FRAME, $shows).($page === null ? '' : "/$page"));
    }

    /** What this browser may see instead, or null for an ordinary visitor. */
    public static function shows(Request $request, Shop $shop): ?string
    {
        $framed = $request->attributes->get(self::FRAME);

        return is_string($framed) ? $framed : self::read($shop, $request->cookies->get(self::COOKIE));
    }

    /** @param key-of<self::LASTS> $for a pass for a frame is no pass for a visit */
    public static function read(Shop $shop, mixed $pass, string $for = 'preview'): ?string
    {
        [$shows, $until] = array_pad(explode('.', is_string($pass) ? $pass : ''), 2, '');

        return preg_match(self::SHOWS, $shows) === 1 && ctype_digit($until) && (int) $until > now()->getTimestamp()
            && hash_equals(self::sign($shop, $for, $shows, (int) $until), (string) $pass)
            ? $shows
            : null;
    }

    /** @param key-of<self::LASTS> $for */
    private static function pass(Shop $shop, string $for, string $shows): string
    {
        return self::sign($shop, $for, $shows, now()->getTimestamp() + self::LASTS[$for]);
    }

    private static function sign(Shop $shop, string $for, string $shows, int $until): string
    {
        return "$shows.$until.".hash_hmac('sha256', "$for|$shop->id|$shows|$until", (string) config('app.key'));
    }
}
