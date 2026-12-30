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
        $own = self::plain($own);
        $text = Words::fromHtml(str_replace([" \u{2014} ", " \u{2013} ", "\u{2014}"], ', ', $text), $most, true);
        $kept = array_filter(self::sentences($text), fn (string $part) => preg_match_all(self::NOT_OURS, $part, $found) === 0
            || ($own !== '' && array_filter($found[0], fn (string $one) => ! str_contains($own, self::plain($one))) === []));

        return trim(implode('', $kept));
    }

    private static function plain(string $text): string
    {
        return preg_replace('/[\s-]+/u', '', mb_strtolower(Phone::latinDigits($text))) ?? '';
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
        return preg_split('/(?<=[।!?\n])|(?<=\.)(?=\s)/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
