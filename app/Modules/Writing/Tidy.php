<?php

namespace App\Modules\Writing;

use App\Modules\Catalogue\Claims;
use App\Support\Phone;
use App\Support\Words;

/** What comes from a writer is text of a stranger: a photo can carry the words of somebody else into it. */
final class Tidy
{
    private const NOT_OURS = '~https?://|www\.|(?<![\p{L}\p{M}\p{N}])[\p{L}\p{N}][\p{L}\p{M}\p{N}_-]*(?:\.|\[\.\]|\(\.\)| ?[\[(]dot[\])] ?)(?:[a-z]{2,}(?![\p{L}\p{M}])|বাংলা)|(?:\+?88)?0?1[3-9][\d -]{8,10}|[০-৯]{6,}|@\w|#\w~iu';

    /** @param string $own what the seller typed. A number or link from there may stay, because it is not of a stranger. */
    public static function text(string $text, int $most, string $own = ''): string
    {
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
        preg_match_all(self::NOT_OURS, $text, $found, PREG_OFFSET_CAPTURE);
        $all = [];
        foreach ($found[0] as [$one, $at]) {
            $isNumber = preg_match('/^[+\d\s-]+$/u', $one) === 1;
            $side = $isNumber ? '[+\d -]' : '\S';
            preg_match("/$side*$/u", substr($text, 0, $at), $before);
            preg_match("/^$side*/u", substr($text, $at + strlen($one)), $after);
            $whole = ($before[0] ?? '').$one.($after[0] ?? '');
            $all[] = $isNumber ? (string) preg_replace(['/\D+/', '/^88(?=01)/'], '', Phone::latinDigits($whole)) : self::link($whole);
        }

        return $all;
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
        return preg_split('/(?<=[।\n])|(?<=[.!?])(?=\s)/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
