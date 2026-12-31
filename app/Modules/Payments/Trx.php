<?php

namespace App\Modules\Payments;

use App\Support\Phone;

/** The numbers of a payment, as people copy them out of a message or an app. */
final class Trx
{
    /** The number of the transaction. The same one always looks the same. Null when it cannot be one. */
    public static function read(string $how, string $typed): ?string
    {
        // Zero and the letter O stay two signs: they are two in the messages as well.
        $trx = strtoupper((string) preg_replace('/[\s\p{Cf}]+|^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', Phone::latinDigits($typed)));
        $shape = $how === 'bank' ? '~^[A-Z0-9](?:[A-Z0-9/-]{2,38})[A-Z0-9]$~D' : '/^[A-Z0-9]{6,20}$/D';

        return preg_match($shape, $trx) === 1 && preg_match('/\d/', $trx) === 1 ? $trx : null;
    }

    /** The number of a wallet, 11 digits. A Rocket account may have one more than the phone it belongs to. */
    public static function wallet(string $how, string $typed): ?string
    {
        $digits = (string) preg_replace('/[\s().-]+/u', '', Phone::latinDigits($typed));

        return preg_match($how === 'rocket' ? '/^(?:\+?88)?(01[3-9]\d{8}\d?)$/D' : '/^(?:\+?88)?(01[3-9]\d{8})$/D', $digits, $found) === 1 ? $found[1] : null;
    }
}
