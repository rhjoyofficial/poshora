<?php

namespace App\Support;

use Illuminate\Http\Request;

final class Typed
{
    /** One typed text. Anybody can send a list under the same name; that counts as nothing typed. */
    public static function text(Request $request, string $name): string
    {
        $value = $request->input($name);

        return is_scalar($value) ? trim((string) $value) : '';
    }
}
