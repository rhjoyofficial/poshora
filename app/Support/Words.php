<?php

namespace App\Support;

use Normalizer;

/** Makes text from outside safe to keep, whoever sent it: a form, a file or another site. */
final class Words
{
    /** The standard form writes these three as two signs, so a name would count as longer than it looks. */
    private const ONE_LETTER = ["\u{09A1}\u{09BC}" => "\u{09DC}", "\u{09A2}\u{09BC}" => "\u{09DD}", "\u{09AF}\u{09BC}" => "\u{09DF}"];

    /**
     * Drops broken UTF-8, control characters and the marks that flip the reading
     * direction (used to disguise names). The joiners that Bangla needs are kept.
     *
     * Some keyboards send one Bangla letter as two signs. They look the same, so they
     * are made the same here, or a search would not find them.
     */
    public static function clean(string $text, bool $lines = false): string
    {
        // No word has this many marks on one letter. Putting a very long run of them
        // in order would keep the server busy for many seconds.
        $text = preg_replace('/([\p{M}\p{Cn}]{16})[\p{M}\p{Cn}]++/u', '$1', mb_scrub($text, 'UTF-8')) ?? '';
        $same = Normalizer::normalize($text, Normalizer::FORM_C);
        $text = strtr($same === false ? $text : $same, self::ONE_LETTER);
        $text = $lines
            ? preg_replace(['/\r\n?|[\x{85}\x{2028}\x{2029}]/u', '/\t/', '/\n{3,}/'], ["\n", ' ', "\n\n"], $text) ?? ''
            : preg_replace('/[\t\r\n\x{85}\x{2028}\x{2029}]+/u', ' ', $text) ?? '';

        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\x{9F}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $text) ?? '';

        // A name that nobody can see is no name. Three of these count as letters, and one as a picture.
        return preg_match('/[^\p{C}\p{Z}\p{M}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{2800}]/u', $text) === 1 ? $text : '';
    }

    /** What a reader of a web page would see, without its code. */
    public static function fromHtml(string $html, int $most, bool $lines = false): string
    {
        // Long enough for any text we keep, short enough for the patterns below.
        $html = mb_strcut($html, 0, 100_000, 'UTF-8');
        $html = preg_replace(['#<(script|style|template|noscript|svg|iframe)\b[^<>]*+>.*?(?:</\1\s*+>|$)#is', '#<!--.*?(?:-->|$)#s'], ' ', $html) ?? '';
        $html = preg_replace(['#<li\b[^<>]*+>#i', '#<(?:br|/p|/div|/li|/h[1-6]|/tr)\b[^<>]*+>#i'], ["\n- ", "\n"], $html) ?? '';
        // Twice, because shops often store text that is coded already. Tags that show up then go too.
        $text = strip_tags(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $text = self::clean(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $lines);
        $text = str_replace(["\u{00A0}", "\u{200B}", "\u{FEFF}"], [' ', '', ''], $text);
        $text = preg_replace(['/ {2,}/', '/ *\n */', '/\n{3,}/', '/(?:^|\n)-(?=\n|$)/'], [' ', "\n", "\n\n", ''], $text) ?? '';

        return self::cut(trim($text), $most);
    }

    /** Cuts between whole letters, so no Bangla sign is left without its letter. */
    public static function cut(string $text, int $most): string
    {
        while (mb_strlen($text) > $most) {
            $text = rtrim(grapheme_substr($text, 0, min((int) grapheme_strlen($text) - 1, $most)) ?: '');
        }

        return $text;
    }
}
