<?php

namespace App\Modules\Payments;

use App\Support\Phone;

/** The numbers of a payment, as people copy them out of a message or an app. */
final class Trx
{
    private const LENGTH = ['bkash' => 10, 'nagad' => 8];

    /** The number of the transaction. The same one always looks the same. Null when it cannot be one. */
    public static function read(string $how, string $typed): ?string
    {
        // Zero and the letter O stay two signs: they are two in the messages as well.
        $trx = strtoupper((string) preg_replace('/[\s\p{Cf}]+|^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', Phone::latinDigits($typed)));
        $shape = $how === 'bank' ? '~^[A-Z0-9](?:[A-Z0-9/-]{4,38})[A-Z0-9]$~D' : '/^[A-Z0-9]{6,20}$/D';

        // Nearly all have a digit, and without that rule any word would do. But chance makes some of letters only, so the full length is enough as well.
        $likely = preg_match('/\d/', $trx) === 1 || strlen($trx) === (self::LENGTH[$how] ?? 0);

        // A number of a bank may have strokes in it, but without them it is long enough to be one of its own.
        $likely = $likely && strlen((string) preg_replace('~[/-]~', '', $trx)) >= 6;

        // The number of a phone is the slip that happens most.
        return preg_match($shape, $trx) === 1 && $likely && ($how === 'bank' || self::wallet('rocket', $trx) === null) ? $trx : null;
    }

    /** The number of a wallet, 11 digits. A Rocket account may have one more than the phone it belongs to. */
    public static function wallet(string $how, string $typed): ?string
    {
        $digits = (string) preg_replace('/[\s().-]+/u', '', Phone::latinDigits($typed));

        return preg_match($how === 'rocket' ? '/^(?:\+?88)?(01[3-9]\d{8}\d?)$/D' : '/^(?:\+?88)?(01[3-9]\d{8})$/D', $digits, $found) === 1 ? $found[1] : null;
    }
}
