<?php

namespace App\Modules\Shopfront;

use App\Support\Phone;

/** Where else a shop can be found. Only pages of these places are taken, so nobody is sent to a stranger from here. */
final class Links
{
    public const PLACES = [
        'facebook' => ['facebook.com', 'fb.com', 'm.me'],
        'instagram' => ['instagram.com'],
        'youtube' => ['youtube.com', 'youtu.be'],
        'tiktok' => ['tiktok.com'],
        'whatsapp' => ['wa.me', 'chat.whatsapp.com'],
    ];

    private const MAPS = ['maps.app.goo.gl', 'maps.google.com', 'google.com', 'goo.gl', 'openstreetmap.org'];

    public const LONG = 300;

    public static function read(string $place, string $typed): ?string
    {
        if ($place === 'whatsapp' && ($phone = Phone::normalise($typed)) !== null) {
            return 'https://wa.me/'.preg_replace('/\D/', '', $phone);
        }

        return self::address($typed, self::PLACES[$place] ?? []);
    }

    public static function map(string $typed): ?string
    {
        $address = self::address($typed, self::MAPS);

        // Google has more than maps.
        return $address !== null && preg_match('~^https://(?:www\.)?(?:google\.com|goo\.gl)/(?!maps(?:[/?@]|$))~', $address) === 1 ? null : $address;
    }

    /** @param list<string> $hosts */
    private static function address(string $typed, array $hosts): ?string
    {
        $typed = trim($typed);
        $typed = preg_match('~^https?://~i', $typed) === 1 ? $typed : "https://$typed";
        // Nothing but what an address is made of: no blanks, quotes, brackets or signs that cannot be seen.
        if (strlen($typed) > self::LONG || preg_match("~^[A-Za-z0-9\-._\~:/?#@!$&*+,;=%]+$~D", $typed) !== 1) {
            return null;
        }
        $parts = parse_url($typed);
        if (! is_array($parts) || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
            return null;
        }
        $host = strtolower($parts['host'] ?? '');
        $bare = (string) preg_replace('/^(?:www|m|web|mobile|bn-in|en-gb)\./', '', $host);
        $path = $parts['path'] ?? '';
        // The front page of such a place is not a page of this shop.
        if (! in_array($bare, $hosts, true) || ($path === '' || $path === '/') && ! isset($parts['query'])) {
            return null;
        }

        return "https://$host$path".(isset($parts['query']) ? "?{$parts['query']}" : '');
    }
}
