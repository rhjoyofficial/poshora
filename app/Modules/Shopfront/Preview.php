<?php

namespace App\Modules\Shopfront;

use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Models\Shop;
use App\Support\Hosts;
use Illuminate\Http\Request;

/**
 * Lets the owner see the shop before buyers do. The admin signs a pass for one
 * shop, one look and one hour; the shop's own address keeps it in a cookie. No
 * admin cookie ever reaches a shop page.
 */
final class Preview
{
    public const COOKIE = 'preview';

    private const SECONDS = 3600;

    /** @param string|null $offer an advert page to begin with, instead of the first page */
    public static function link(Shop $shop, string $look, ?string $offer = null): string
    {
        return Hosts::url($shop->address(), '/preview?pass='.self::pass($shop, $look, now()->getTimestamp() + self::SECONDS).($offer === null ? '' : '&offer='.rawurlencode($offer)));
    }

    /** The look this browser may preview, or null for an ordinary visitor. */
    public static function look(Request $request, Shop $shop): ?string
    {
        return self::read($shop, $request->cookies->get(self::COOKIE));
    }

    public static function read(Shop $shop, mixed $pass): ?string
    {
        [$look, $until] = array_pad(explode('.', is_string($pass) ? $pass : ''), 2, '');

        return in_array($look, ShopFront::LOOKS, true) && ctype_digit($until) && (int) $until > now()->getTimestamp()
            && hash_equals(self::pass($shop, $look, (int) $until), (string) $pass)
            ? $look
            : null;
    }

    private static function pass(Shop $shop, string $look, int $until): string
    {
        return "$look.$until.".hash_hmac('sha256', "preview|$shop->id|$look|$until", (string) config('app.key'));
    }
}
