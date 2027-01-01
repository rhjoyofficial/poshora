<?php

namespace App\Modules\Signs;

/** Cuts the empty room around a sign, or it would stand very small beside the name of the shop. */
final class Trim
{
    private const MOST = 2048;

    /** It is looked for on a small copy, where that takes no time. */
    private const LOOK = 128;

    /** @return string|null null if this is no picture, or there is nothing on it */
    public static function around(string $file): ?string
    {
        $size = @getimagesizefromstring($file);
        if ($size === false || $size[0] < 64 || $size[1] < 64 || max($size[0], $size[1]) > self::MOST || ($picture = @imagecreatefromstring($file)) === false) {
            return null;
        }
        [$width, $height] = [imagesx($picture), imagesy($picture)];
        $small = imagecreatetruecolor(self::LOOK, self::LOOK);
        imagealphablending($small, false);
        imagecopyresampled($small, $picture, 0, 0, 0, 0, self::LOOK, self::LOOK, $width, $height);

        [$left, $top, $right, $bottom] = [self::LOOK, self::LOOK, -1, -1];
        for ($y = 0; $y < self::LOOK; $y++) {
            for ($x = 0; $x < self::LOOK; $x++) {
                // 127 is nothing at all.
                if ((imagecolorat($small, $x, $y) >> 24 & 127) < 112) {
                    [$left, $top, $right, $bottom] = [min($left, $x), min($top, $y), max($right, $x), max($bottom, $y)];
                }
            }
        }
        if ($right < 0) {
            return null;
        }
        // One step more on each side, because the small copy is rough.
        [$left, $top, $right, $bottom] = [max(0, $left - 1), max(0, $top - 1), min(self::LOOK, $right + 2), min(self::LOOK, $bottom + 2)];
        $cut = imagecrop($picture, [
            'x' => $x = intdiv($left * $width, self::LOOK), 'y' => $y = intdiv($top * $height, self::LOOK),
            'width' => max(1, intdiv($right * $width, self::LOOK) - $x), 'height' => max(1, intdiv($bottom * $height, self::LOOK) - $y),
        ]);
        if ($cut === false) {
            return null;
        }
        imagesavealpha($cut, true);
        ob_start();
        imagepng($cut);

        return (string) ob_get_clean();
    }
}
