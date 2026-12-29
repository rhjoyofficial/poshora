<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\TransformsRequest;

/**
 * Drops broken UTF-8, control characters and the marks that flip the reading
 * direction (used to disguise names). The joiners that Bangla needs are kept.
 */
final class CleanText extends TransformsRequest
{
    protected function transform($key, $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        // Every text is one line, until a form needs more and is named here.
        $value = preg_replace('/[\t\r\n\x{85}\x{2028}\x{2029}]+/u', ' ', mb_scrub($value, 'UTF-8')) ?? '';

        return preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F-\x{9F}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $value);
    }
}
