<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\TransformsRequest;
use Normalizer;

/**
 * Drops broken UTF-8, control characters and the marks that flip the reading
 * direction (used to disguise names). The joiners that Bangla needs are kept.
 *
 * Some keyboards send one Bangla letter as two signs. They look the same, so they
 * are made the same here, or a search would not find them.
 */
final class CleanText extends TransformsRequest
{
    private const LONG_TEXTS = ['description', 'body'];

    /** The standard form writes these three as two signs, so a name would count as longer than it looks. */
    private const ONE_LETTER = ["\u{09A1}\u{09BC}" => "\u{09DC}", "\u{09A2}\u{09BC}" => "\u{09DD}", "\u{09AF}\u{09BC}" => "\u{09DF}"];

    protected function transform($key, $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        // No word has this many marks on one letter. Putting a very long run of them
        // in order would keep the server busy for many seconds.
        $value = preg_replace('/([\p{M}\p{Cn}]{16})[\p{M}\p{Cn}]++/u', '$1', mb_scrub($value, 'UTF-8')) ?? '';
        $same = Normalizer::normalize($value, Normalizer::FORM_C);
        $value = strtr($same === false ? $value : $same, self::ONE_LETTER);
        // Every text is one line, except the ones named here.
        $value = in_array($key, self::LONG_TEXTS, true)
            ? preg_replace(['/\r\n?|[\x{85}\x{2028}\x{2029}]/u', '/\t/', '/\n{3,}/'], ["\n", ' ', "\n\n"], $value) ?? ''
            : preg_replace('/[\t\r\n\x{85}\x{2028}\x{2029}]+/u', ' ', $value) ?? '';

        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\x{9F}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $value);
    }
}
