<?php

namespace App\Modules\Import\Sources;

use App\Support\Page;

final class Json
{
    /** @return array<mixed> empty if it is something else */
    public static function read(Page $page): array
    {
        return $page->isGood() ? self::decode($page->body) : [];
    }

    /** @return array<mixed> */
    public static function decode(string $text): array
    {
        $data = json_decode($text, true, 40, JSON_INVALID_UTF8_SUBSTITUTE | JSON_BIGINT_AS_STRING);

        return is_array($data) ? $data : [];
    }

    /** Text or a number, else nothing. */
    public static function text(mixed $value): string
    {
        return is_string($value) || is_int($value) || is_float($value) ? trim((string) $value) : '';
    }
}
