<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * A short sign for what a form showed when it was opened. A page that stayed open
 * while somebody else saved has an old sign, and may not undo their work.
 */
final class Stamp
{
    /** @param list<string> $fields */
    public static function of(Model $row, array $fields): string
    {
        return substr(sha1(json_encode(array_map(fn (string $field) => $row->getRawOriginal($field), $fields), JSON_THROW_ON_ERROR)), 0, 16);
    }

    /**
     * @param  Model  $row  read under a lock, so nobody changes it in between
     * @param  list<string>  $fields
     */
    public static function check(Model $row, array $fields, mixed $seen): void
    {
        if (! is_string($seen) || ! hash_equals(self::of($row, $fields), $seen)) {
            throw ValidationException::withMessages(['seen' => __('seller.changed_by_other')]);
        }
    }
}
