<?php

namespace App\Modules\Shopfront;

use App\Support\Phone;

/** Where else a shop can be found. Only pages of these places are taken, so nobody is sent to a stranger from here. */
final class Links
{
    public const PLACES = [
        'facebook' => ['facebook.com', 'fb.com', 'fb.me', 'm.me'],
        'instagram' => ['instagram.com'],
        'youtube' => ['youtube.com', 'youtu.be'],
        'tiktok' => ['tiktok.com', 'vt.tiktok.com', 'vm.tiktok.com'],
        'whatsapp' => ['wa.me', 'chat.whatsapp.com'],
    ];

    /**
     * All that is kept after the question mark. Every page that sends people on needs to be told where to, and that
     * goes with the rest: a list of such pages would never be complete.
     */
    private const KEPT = ['id', 'v', 'list', 'q', 'll', 'z', 'cid', 'api', 'query', 'query_place_id', 'place_id', 'mlat', 'mlon'];

    /** These are nobody's page, so they are told to be wrong and not only made harmless. */
    private const ONWARD = '~^/+(?:l\.php|flx|sharer|share\.php|dialog|login|redirect|attribution_link|signin|url|link)(?:[/.]|$)~i';

    private const MAPS = ['maps.app.goo.gl', 'maps.google.com', 'google.com', 'google.com.bd', 'goo.gl', 'openstreetmap.org'];

    public const LONG = 300;

    /** The name of the place stands in it, and one Bangla letter takes nine signs there. */
    public const LONG_MAP = 1000;

    /** As it is copied, with much at its end that is not kept. */
    public const TYPED = 2000;

    public static function read(string $place, string $typed): ?string
    {
        if ($place === 'whatsapp' && ($phone = Phone::normalise($typed)) !== null) {
            return 'https://wa.me/'.preg_replace('/\D/', '', $phone);
        }
        // What WhatsApp itself makes of its short address.
        if ($place === 'whatsapp' && preg_match('~^(?:https?://)?api\.whatsapp\.com/send/?\?(.+)$~i', trim($typed), $found) === 1) {
            parse_str($found[1], $asked);
            $phone = is_string($asked['phone'] ?? null) ? Phone::normalise(trim($asked['phone'])) : null;

            return $phone === null ? null : self::read($place, $phone);
        }
        $address = self::address($typed, self::PLACES[$place] ?? [])['address'] ?? null;

        return $address === null || strlen($address) > self::LONG ? null : $address;
    }

    public static function map(string $typed): ?string
    {
        // A name copied as it is read. And with a photo open the link carries the address of the photo, which leads away.
        $typed = strtr(trim($typed), [' ' => '%20', '|' => '%7C', '’' => '%E2%80%99', '‘' => '%E2%80%98']);
        $typed = preg_replace('~/data=[^/?#]*https?:%2F%2F[^/?#]*~i', '', $typed) ?? '';
        $found = self::address($typed, self::MAPS);
        // Google has more than maps, and some of it sends people on to anywhere.
        $isMap = match ($found['bare'] ?? null) {
            null => false,
            'google.com', 'google.com.bd', 'goo.gl' => preg_match('~^/maps(?:[/@]|$)~D', $found['path']) === 1,
            'maps.google.com' => preg_match('~^/?$|^/maps(?:[/@]|$)~D', $found['path']) === 1,
            default => true,
        };

        return $found !== null && $isMap && strlen($found['address']) <= self::LONG_MAP ? $found['address'] : null;
    }

    /**
     * @param  list<string>  $hosts
     * @return array{address: string, bare: string, path: string}|null
     */
    private static function address(string $typed, array $hosts): ?array
    {
        $typed = trim($typed);
        $typed = preg_match('~^https?://~i', $typed) === 1 ? $typed : "https://$typed";
        // Names of places have these, and some browsers copy letters as they are.
        $typed = preg_replace_callback("/[\p{L}\p{M}\p{N}'()]+/u", fn (array $part) => strtr(preg_match('/^[\x00-\x7F]+$/D', $part[0]) === 1 ? $part[0] : rawurlencode($part[0]), ["'" => '%27', '(' => '%28', ')' => '%29']), $typed) ?? '';
        // Nothing but what an address is made of: no blanks, quotes, brackets or signs that cannot be seen.
        if (strlen($typed) > self::TYPED || preg_match("~^[A-Za-z0-9\-._\~:/?#@!$&*+,;=%]+$~D", $typed) !== 1) {
            return null;
        }
        $parts = parse_url($typed);
        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }
        $host = strtolower($parts['host'] ?? '');
        $bare = (string) preg_replace('/^(?:www|m|web|mobile|bn-in|en-gb)\.(?=[^.]+\.)/', '', $host);
        $path = $parts['path'] ?? '';
        // A browser walks back over dots before it asks, also over written out ones, so the page would be another one than we looked at.
        $plain = str_replace('\\', '/', rawurldecode(rawurldecode($path)));
        if (preg_match('~(?:^|/)\.{1,2}(?:/|$)|//~', $plain) === 1 || preg_match(self::ONWARD, $plain) === 1) {
            return null;
        }
        // The front page of such a place is not a page of this shop.
        if (! in_array($bare, $hosts, true) || ($path === '' || $path === '/') && ! isset($parts['query'])) {
            return null;
        }

        parse_str($parts['query'] ?? '', $asked);
        $kept = array_filter($asked, fn (mixed $value, int|string $key) => in_array($key, self::KEPT, true) && is_string($value) && preg_match('~^[^/:\\\\]{1,200}$~Du', $value) === 1, ARRAY_FILTER_USE_BOTH);

        return ['address' => "https://$host$path".($kept === [] ? '' : '?'.http_build_query($kept)), 'bare' => $bare, 'path' => $path];
    }
}
