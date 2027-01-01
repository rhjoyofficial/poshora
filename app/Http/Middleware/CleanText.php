<?php

namespace App\Http\Middleware;

use App\Support\Words;
use Illuminate\Foundation\Http\Middleware\TransformsRequest;

final class CleanText extends TransformsRequest
{
    private const LONG_TEXTS = ['description', 'body', 'text', 'message'];

    protected function transform($key, $value): mixed
    {
        // Every text is one line, except the ones named here.
        return is_string($value) ? Words::clean($value, in_array($key, self::LONG_TEXTS, true)) : $value;
    }
}
