<?php

namespace App\Modules\Domains;

use App\Support\Hosts;

/** A domain as the owner typed it, turned into the name the shop will use. */
final readonly class OwnDomain
{
    /** Never sold to anybody, so never a real domain. */
    private const NOT_REAL = ['test', 'example', 'invalid', 'localhost', 'local', 'internal', 'arpa', 'onion'];

    /** In example.com.bd the ending has two parts. */
    private const SECOND_LEVEL = ['com', 'net', 'org', 'edu', 'gov', 'ac', 'co', 'info', 'mil', 'gen', 'ltd', 'me', 'tv', 'sch'];

    /** Bought names with a two part ending that the list above does not know. */
    private const OTHER_ENDINGS = ['my.id', 'web.id', 'or.id', 'or.jp', 'ne.jp', 'firm.in', 'ind.in'];

    /** A certificate has no room for a longer one. */
    private const LONGEST = 64;

    private function __construct(public string $host, public ?string $bare) {}

    public static function read(string $typed): ?self
    {
        $name = trim(preg_replace('#^(?:[a-z][a-z0-9+.-]*:)?/+#i', '', trim($typed)) ?? '');
        $name = rtrim(explode('/', explode('?', explode('#', $name)[0])[0])[0], '.');

        if ($name === '' || strlen($name) > 253) {
            return null;
        }

        $name = idn_to_ascii(mb_strtolower($name), IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);

        if ($name === false || preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?:[a-z]{2,63}|xn--[a-z0-9-]{1,59})$/D', $name) !== 1) {
            return null;
        }

        $root = self::root($name);

        if ($root === null || in_array(substr($name, (int) strrpos($name, '.') + 1), self::NOT_REAL, true)) {
            return null;
        }

        // Many domain sellers cannot point a bare name at another name, so the
        // shop opens on www and the bare name forwards to it.
        $own = in_array($name, [$root, "www.$root"], true) ? new self("www.$root", $root) : new self($name, null);

        return strlen($own->host) > self::LONGEST || Hosts::isOurs($own->host) || Hosts::isOurs($own->bare ?? $own->host) ? null : $own;
    }

    /** The part before the bought name: "www", or "shop" in shop.example.com. */
    public static function label(string $host): string
    {
        return substr($host, 0, -strlen((string) self::root($host)) - 1);
    }

    /** The name that was bought, or null if this is only an ending such as com.bd. */
    private static function root(string $name): ?string
    {
        $parts = explode('.', $name);
        $last = count($parts) - 1;
        $ending = strlen($parts[$last]) === 2 && (
            in_array($parts[$last - 1], self::SECOND_LEVEL, true) || in_array($parts[$last - 1].'.'.$parts[$last], self::OTHER_ENDINGS, true)
        ) ? 2 : 1;

        $root = array_slice($parts, -$ending - 1);

        // In www.com.bd nothing was bought: it is www in front of an ending.
        return count($parts) > $ending && $root[0] !== 'www' ? implode('.', $root) : null;
    }
}
