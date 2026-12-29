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
    private const LONG_TEXTS = ['description'];

    protected function transform($key, $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $value = mb_scrub($value, 'UTF-8');
        $same = Normalizer::normalize($value, Normalizer::FORM_C);
        $value = $same === false ? $value : $same;
        // Every text is one line, except the ones named here.
        $value = in_array($key, self::LONG_TEXTS, true)
            ? preg_replace(['/\r\n?|[\x{85}\x{2028}\x{2029}]/u', '/\t/', '/\n{3,}/'], ["\n", ' ', "\n\n"], $value) ?? ''
            : preg_replace('/[\t\r\n\x{85}\x{2028}\x{2029}]+/u', ' ', $value) ?? '';

        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\x{9F}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $value);
    }
}
