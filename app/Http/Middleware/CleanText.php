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
        return is_string($value)
            ? preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', mb_scrub($value, 'UTF-8'))
            : $value;
    }
}
