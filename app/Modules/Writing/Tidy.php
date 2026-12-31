<?php

namespace App\Modules\Writing;

use App\Modules\Catalogue\Claims;
use App\Support\Words;
use IntlChar;
use Normalizer;

/** What comes from a writer is text of a stranger: a photo can carry the words of somebody else into it. */
final class Tidy
{
    private const NOT_OURS = '~(?:https?|hxxps?):/|www\.|'
        // A name with an ending, also when somebody tries to hide the dot. Bangla without a space after the full stop is no address.
        .'(?<![\p{L}\p{M}\p{N}])[\p{L}\p{N}][\p{L}\p{M}\p{N}_-]*(?:(?:\.|\[\.\]|\(\.\)| ?[\[(]dot[\])] ?)(?:(?:(?!\p{Bengali})\p{L}){2,}|বাংলা|কম(?![\p{L}\p{M}]| ?(?:দাম|খরচ|টাকা|মূল্য)))'
        // "Net" is also cloth: a polka dot net saree, net sleeves, or one of a list.
        .'|(?: ?[.·•] ?| dot )(?:com|org|xyz)(?![\p{L}\p{M}])|[·•](?:shop|info|link|bd|store|online|site)(?![\p{L}\p{M}])'
        .'| ?\.net(?![\p{L}\p{M}])|(?: ?\. |(?<!polka) dot )net(?![\p{L}\p{M}])'.self::CLOTH.'| ?ডট ?কম(?![\p{L}\p{M}]| ?(?:দাম|খরচ|টাকা|মূল্য)))|'
        .'(?<![\p{L}\p{M}\p{N}·•])[\p{L}\p{N}][\p{L}\p{M}\p{N}_-]*[·•]net(?![\p{L}\p{M}]| ?[·•])|'
        // A mobile number however it is broken up, or with one sign in its middle, or without its zero.
        .'(?<!\d)(?:\+?8'.self::GAP.'8'.self::GAP.')?0'.self::GAP.'1'.self::GAP.'[3-9](?:'.self::GAP.'\d){8}|(?<!\d)01[3-9]\d\d ?[,:;+] ?\d(?:[ ,.-]?\d){5}(?!\d)|(?<!\d)(?<!\d\.)1[3-9]\d\d-?\d{6}(?!\d|\.\d)|'
        // Any other number that begins with a zero, and one from abroad.
        .'(?<!\d)0\d(?:-?\d){6,9}(?!\d)|\+\d(?:[ -]?\d){8,14}(?!\d)|'
        .'@ ?(?!(?:tk|bdt|taka|টাকা)(?![\p{L}\p{M}]))\p{L}|@\w|#\w~iu';

    /** What people put between the digits of a number. No comma: "38, 40, 42" are sizes. */
    private const GAP = '[ ._()/·•-]{0,3}';

    private const CLOTH = '(?! (?:weight|wt|content|price|sarees?|sari|blouses?|sleeves?|fabric|cloth|dress(?:es)?|kurtis?|gowns?|lehengas?|orna|dupatta|kameez|three)(?![\p{L}\p{M}]))';

    /** A day is no phone number, although it begins with a zero. */
    private const DAY = '~^(?:(?:0?[1-9]|[12]\d|3[01])([-/.])(?:0?[1-9]|1[0-2])\1(?:19|20)\d\d|20\d\d([-/.])(?:0?[1-9]|1[0-2])\2(?:0?[1-9]|[12]\d|3[01]))$~';

    /** @param string $own what the seller typed. A number or link from there may stay, because it is not of a stranger. */
    public static function text(string $text, int $most, string $own = ''): string
    {
        // Between two numbers a long dash is a short one.
        $text = (string) preg_replace(['/(?<=\p{Nd}) [\x{2013}\x{2014}] (?=\p{Nd})/u', '/(?<=\p{Nd}) ?\x{2014} ?(?=\p{Nd})/u'], [' - ', '-'], $text);
        $text = Words::fromHtml(str_replace([" \u{2014} ", " \u{2013} ", "\u{2014}"], ', ', $text), $most, true);
        $typed = self::foreign($own);
        $kept = array_filter(self::sentences($text), fn (string $part) => array_diff(self::foreign($part), $typed) === []);

        return trim(implode('', $kept));
    }

    /**
     * Every link, number and name in a text, each one whole: "@shop" typed by the seller
     * must not open the door for "@shop-help", nor one link for another.
     *
     * @return list<string>
     */
    private static function foreign(string $text): array
    {
        // From one day to another is no number.
        $text = (string) preg_replace('~(?<=(?:0[1-9]|1[0-2])[-/.](?:19|20)\d\d)-(?=(?:0?[1-9]|[12]\d|3[01])[-/.](?:0?[1-9]|1[0-2])[-/.](?:19|20)\d\d(?!\d))~', ' to ', self::plain($text));
        if (preg_match_all(self::NOT_OURS, $text, $found, PREG_OFFSET_CAPTURE) === false) {
            // Too much to look through. Then nothing of it is ours.
            return [$text];
        }
        $all = [];
        foreach ($found[0] as [$one, $at]) {
            $isNumber = preg_match('~^[+\d ,:;._()/·•-]+$~u', $one) === 1;
            // Only a day that stands alone. With more digits beside it, it could be a part of a number.
            if ($isNumber && preg_match(self::DAY, $one) === 1 && preg_match('~(?:[\p{L}\p{N}/?=._-]|\d[ ._()/·•-]{1,3})$~u', substr($text, 0, $at)) !== 1 && preg_match('~^[ ._()/·•-]{0,3}\d{3}~u', substr($text, $at + strlen($one))) !== 1) {
                continue;
            }
            $side = $isNumber ? '[+\d -]' : '\S';
            preg_match("/$side*$/u", substr($text, 0, $at), $before);
            preg_match("/^$side*/u", substr($text, $at + strlen($one)), $after);
            $whole = ($before[0] ?? '').$one.($after[0] ?? '');
            $all[] = $isNumber ? (string) preg_replace(['/\D+/', '/^88(?=01)/'], '', $whole) : self::link($whole);
        }

        return $all;
    }

    /** Letters and digits that only look different, and signs that nobody sees, hide nothing from us. */
    private static function plain(string $text): string
    {
        $text = (string) (Normalizer::normalize($text, Normalizer::FORM_KC) ?: $text);
        $text = preg_replace(['/[\p{Cf}\x{034F}\x{FE00}-\x{FE0F}]/u', '/[\x{3002}\x{2219}]/u', '/[\p{Pd}\x{2212}]/u'], ['', '.', '-'], $text) ?? '';

        return (string) preg_replace_callback('/(?![0-9])\p{Nd}/u', fn (array $one) => (string) IntlChar::charDigitValue($one[0]), $text);
    }

    /** Only the name of a site or a person is the same in capitals. What follows is not: bit.ly/Ab is not bit.ly/ab. */
    private static function link(string $whole): string
    {
        $whole = (string) preg_replace('/^[^@#\p{L}\p{N}]+|[\p{P}\p{S}]+$/u', '', $whole);
        preg_match('~^((?:https?://)?[^/?#]*)(.*)$~isu', $whole, $parts);
        [, $name, $rest] = $parts + ['', $whole, ''];
        $name = mb_strtolower($name);
        // The end of a word in Bangla may hang on a name, as in "shop.com-এ".
        $rest === '' && $name = (string) preg_replace('/(?<=[a-z0-9_])-?(?:এর|এ|ের|ে|তে|কে|র)$/u', '', $name);

        return $name.$rest;
    }

    /** Only the sentences that need no proof. */
    public static function withoutClaims(string $text): string
    {
        $text = trim(implode('', array_filter(self::sentences($text), fn (string $part) => Claims::in($part) === [])));

        return Claims::in($text) === [] ? $text : '';
    }

    /** @return list<string> each with its end, so together they are the text again */
    private static function sentences(string $text): array
    {
        return preg_split('/(?<=[।\n])|(?<=[.!?])(?=\s)(?!\s(?:(?i:com|org|xyz)(?![\p{L}\p{M}])|net(?![\p{L}\p{M}])'.self::CLOTH.'))(?<!\d\.)|(?<=\d\.)(?=\s)(?!\s\d)/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
