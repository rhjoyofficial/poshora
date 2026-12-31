<?php

namespace App\Support;

/** The six digits that an authenticator app shows for half a minute (RFC 6238). */
final class Totp
{
    public const SECONDS = 30;

    private const LETTERS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** 160 bits, written with 32 letters. */
    public static function newSecret(): string
    {
        $bits = '';
        foreach (str_split(random_bytes(20)) as $byte) {
            $bits .= sprintf('%08b', ord($byte));
        }

        return implode('', array_map(fn (string $five) => self::LETTERS[(int) bindec($five)], str_split($bits, 5)));
    }

    public static function at(string $secret, int $step): string
    {
        $hash = hash_hmac('sha1', pack('J', $step), self::bytes($secret), true);
        $from = ord($hash[19]) & 15;
        $number = (ord($hash[$from]) & 127) << 24 | ord($hash[$from + 1]) << 16 | ord($hash[$from + 2]) << 8 | ord($hash[$from + 3]);

        return str_pad((string) ($number % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    /** The half minute this code belongs to, or null. A clock may be one step off. */
    public static function step(string $secret, string $code, int $time, int $after): ?int
    {
        $now = intdiv($time, self::SECONDS);

        foreach ([$now, $now - 1, $now + 1] as $step) {
            if ($step > $after && hash_equals(self::at($secret, $step), $code)) {
                return $step;
            }
        }

        return null;
    }

    private static function bytes(string $secret): string
    {
        $bits = '';
        foreach (str_split($secret) as $letter) {
            $bits .= sprintf('%05b', (int) strpos(self::LETTERS, $letter));
        }

        return implode('', array_map(fn (string $eight) => chr((int) bindec($eight) & 255), array_filter(str_split($bits, 8), fn (string $part) => strlen($part) === 8)));
    }
}
