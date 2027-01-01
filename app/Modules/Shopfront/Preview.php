<?php

namespace App\Modules\Shopfront;

use App\Modules\Help\SupportLook;
use App\Modules\Shops\Models\Shop;
use App\Support\Hosts;
use Illuminate\Http\Request;

/**
 * Lets the people of a shop see it in another way than buyers do now. The admin signs a
 * pass for one shop and one thing to see: a look, a draft or an older design. The shop's
 * own address keeps it in a cookie, or shows it once inside a frame of the admin. No
 * admin cookie ever reaches a shop page. A pass for one of us ends with the look of the owner's yes.
 */
final class Preview
{
    public const COOKIE = 'preview';

    /** Set on a request whose answer may stand in a frame of the admin. */
    public const FRAME = 'frame';

    /** The design as it is for buyers now, also when the shop is not open. */
    public const LIVE = 'live';

    private const SHOWS = '/^(?:loom|orchard|reading|live|(?:draft|version|news)-[1-9][0-9]{0,17})$/D';

    /** How long a pass is good for, in seconds. */
    private const LASTS = ['preview' => 3600, self::FRAME => 600];

    /** @param string|null $offer an advert page to begin with, instead of the first page */
    public static function link(Shop $shop, string $shows, ?string $offer = null, ?SupportLook $look = null): string
    {
        return Hosts::url($shop->address(), '/preview?pass='.self::pass($shop, 'preview', $shows, $look).($offer === null ? '' : '&offer='.rawurlencode($offer)));
    }

    /** @param string|null $page an own page of the shop, instead of the first page */
    public static function frame(Shop $shop, string $shows, ?string $page = null, ?SupportLook $look = null): string
    {
        return Hosts::url($shop->address(), '/draft/'.self::pass($shop, self::FRAME, $shows, $look).($page === null ? '' : "/$page"));
    }

    /** What this browser may see instead, or null for an ordinary visitor. */
    public static function shows(Request $request, Shop $shop): ?string
    {
        $framed = $request->attributes->get(self::FRAME);

        return is_string($framed) ? $framed : self::read($shop, $request->cookies->get(self::COOKIE));
    }

    /** The one piece of news that a pass opens before its time. */
    public static function news(?string $shows): ?int
    {
        return $shows !== null && str_starts_with($shows, 'news-') ? (int) substr($shows, 5) : null;
    }

    /** @param key-of<self::LASTS> $for a pass for a frame is no pass for a visit */
    public static function read(Shop $shop, mixed $pass, string $for = 'preview'): ?string
    {
        $parts = explode('.', is_string($pass) ? $pass : '');
        [$shows, $until] = array_pad($parts, 2, '');
        $look = count($parts) === 4 && ctype_digit($parts[2]) && strlen($parts[2]) < 19 ? (int) $parts[2] : null;

        return preg_match(self::SHOWS, $shows) === 1 && ctype_digit($until) && (int) $until > now()->getTimestamp()
            && hash_equals(self::sign($shop, $for, $shows, (int) $until, $look), (string) $pass)
            && ($look === null || SupportLook::isOpen($look))
            ? $shows
            : null;
    }

    /** @param key-of<self::LASTS> $for */
    private static function pass(Shop $shop, string $for, string $shows, ?SupportLook $look): string
    {
        return self::sign($shop, $for, $shows, now()->getTimestamp() + self::LASTS[$for], $look?->id);
    }

    private static function sign(Shop $shop, string $for, string $shows, int $until, ?int $look): string
    {
        $of = $look === null ? '' : "$look.";

        return "$shows.$until.$of".hash_hmac('sha256', "$for|$shop->id|$shows|$until|$of", (string) config('app.key'));
    }
}
