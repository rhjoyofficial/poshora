<?php

namespace App\Support;

/** Bangladeshi mobile numbers, always kept as +8801XXXXXXXXX. */
final class Phone
{
    public static function normalise(?string $input): ?string
    {
        $digits = preg_replace('/[\s\-().]/u', '', self::latinDigits($input ?? ''));

        return preg_match('/^(?:\+?88)?(01[3-9]\d{8})$/D', (string) $digits, $found)
            ? '+88'.$found[1]
            : null;
    }

    public static function latinDigits(string $text): string
    {
        return strtr($text, [
            '০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4',
            '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9',
        ]);
    }

    public static function local(?string $phone): string
    {
        // A buyer on WhatsApp can have a number from anywhere. That one is shown whole.
        return $phone === null ? '' : (str_starts_with($phone, '+880') ? substr($phone, 3) : $phone);
    }
}
