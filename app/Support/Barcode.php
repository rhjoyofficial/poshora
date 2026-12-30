<?php

namespace App\Support;

use InvalidArgumentException;

/** Code 128 as one SVG path. Any cheap scanner reads it, and it stays sharp on every printer. Digits, or the letters and signs of a courier's code. */
final class Barcode
{
    private const START_B = 104;

    private const START_C = 105;

    private const TO_B = 100;

    /** Widths of the bars and gaps of each sign, from the standard. */
    private const SIGNS = '212222 222122 222221 121223 121322 131222 122213 122312 132212 221213 221312 231212 112232 122132 122231 113222 123122 123221 223211 221132 221231 213212 223112 312131 311222 321122 321221 312212 322112 322211 212123 212321 232121 111323 131123 131321 112313 132113 132311 211313 231113 231311 112133 112331 132131 113123 113321 133121 313121 211331 231131 213113 213311 213131 311123 311321 331121 312113 312311 332111 314111 221411 431111 111224 111422 121124 121421 141122 141221 112214 112412 122114 122411 142112 142211 241211 221114 413111 241112 134111 111242 121142 121241 114212 124112 124211 411212 421112 421211 212141 214121 412121 111143 111341 131141 114113 114311 411113 411311 113141 114131 311141 411131 211412 211214 211232 2331112';

    private const STOP = 106;

    /** @return list<int> */
    public static function codes(string $digits): array
    {
        if (preg_match('/^[\x20-\x7e]{1,60}$/D', $digits) !== 1) {
            throw new InvalidArgumentException('This text cannot become a barcode.');
        }
        if (preg_match('/^\d{1,30}$/D', $digits) !== 1) {
            return self::close([self::START_B, ...array_map(fn (string $sign) => ord($sign) - 32, str_split($digits))]);
        }

        // Two digits fit in one sign. A single one at the end needs the other alphabet.
        $pairs = str_split($digits, 2);
        $last = strlen(end($pairs)) === 1 ? array_pop($pairs) : null;
        $codes = $pairs === [] ? [self::START_B] : [self::START_C, ...array_map(intval(...), $pairs)];
        if ($last !== null) {
            $codes = [...$codes, ...($pairs === [] ? [] : [self::TO_B]), ord($last) - 32];
        }

        return self::close($codes);
    }

    /**
     * @param  list<int>  $codes
     * @return list<int> with the sum that lets a scanner notice a misread
     */
    private static function close(array $codes): array
    {
        $sum = $codes[0];
        foreach (array_slice($codes, 1) as $place => $code) {
            $sum += ($place + 1) * $code;
        }

        return [...$codes, $sum % 103, self::STOP];
    }

    public static function svg(string $digits): string
    {
        $signs = explode(' ', self::SIGNS);
        $x = 10;
        $path = '';
        foreach (self::codes($digits) as $code) {
            foreach (str_split($signs[$code]) as $i => $width) {
                $path .= $i % 2 === 0 ? "M$x 0h{$width}v40h-{$width}z" : '';
                $x += (int) $width;
            }
        }
        $x += 10;

        // Ten empty units on both sides belong to the code.
        return "<svg class=\"barcode\" viewBox=\"0 0 $x 40\" preserveAspectRatio=\"none\" shape-rendering=\"crispEdges\" role=\"img\" aria-label=\"".e($digits)."\"><path d=\"$path\"/></svg>";
    }
}
