<?php

namespace App\Modules\Import\Sources;

use App\Support\Page;

final class Json
{
    /** A list of 250 products with all their kinds has about 60,000 parts. */
    private const MOST_PARTS = 200_000;

    /** @return array<mixed> empty if it is something else */
    public static function read(Page $page): array
    {
        return $page->isGood() ? self::decode($page->body) : [];
    }

    /** @return array<mixed> */
    public static function decode(string $text): array
    {
        // A few letters of text can become hundreds of bytes in memory.
        if (substr_count($text, '{') + substr_count($text, '[') > self::MOST_PARTS) {
            return [];
        }
        $data = json_decode($text, true, 40, JSON_INVALID_UTF8_SUBSTITUTE | JSON_BIGINT_AS_STRING);

        return is_array($data) ? $data : [];
    }

    /** Text or a number, else nothing. */
    public static function text(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? trim((string) $value) : '';
    }
}
