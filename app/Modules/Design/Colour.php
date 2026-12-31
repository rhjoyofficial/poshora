<?php

namespace App\Modules\Design;

use App\Modules\Shopfront\Models\ShopFront;

/** The one colour a seller may choose. Whatever it is, the words on it and beside it stay readable. */
final readonly class Colour
{
    /** What a page needs so that everybody can read it. */
    private const ENOUGH = 4.5;

    /** The ground of each look, the same as in shop.css. */
    public const PAGES = ['loom' => '#fdfefd', 'orchard' => '#f5faeb', 'reading' => '#eef1f2'];

    /** How much of the colour is in the soft areas. */
    private const SOFT = 0.1;

    private function __construct(public string $hex, public string $soft, public bool $changed) {}

    /** @param value-of<ShopFront::LOOKS> $look */
    public static function on(string $look, string $hex): self
    {
        $page = self::parts(self::PAGES[$look]);
        $wanted = $colour = self::parts($hex);
        while (self::contrast($colour, $page) < self::ENOUGH) {
            $colour = array_map(fn (int $part) => (int) floor($part * 0.96), $colour);
        }
        $soft = array_map(fn (int $part, int $ground) => (int) round($part * self::SOFT + $ground * (1 - self::SOFT)), $colour, $page);

        return new self(self::hex($colour), self::hex($soft), $colour !== $wanted);
    }

    public static function isOne(mixed $hex): bool
    {
        return is_string($hex) && preg_match('/^#[0-9a-f]{6}$/D', $hex) === 1;
    }

    /**
     * @param  array<int, int>  $a
     * @param  array<int, int>  $b
     */
    public static function contrast(array $a, array $b): float
    {
        [$light, $dark] = [max(self::light($a), self::light($b)), min(self::light($a), self::light($b))];

        return ($light + 0.05) / ($dark + 0.05);
    }

    /** @return array{int, int, int} */
    public static function parts(string $hex): array
    {
        return [(int) hexdec(substr($hex, 1, 2)), (int) hexdec(substr($hex, 3, 2)), (int) hexdec(substr($hex, 5, 2))];
    }

    /** @param array<int, int> $parts */
    private static function hex(array $parts): string
    {
        return vsprintf('#%02x%02x%02x', $parts);
    }

    /** @param array<int, int> $parts */
    private static function light(array $parts): float
    {
        [$red, $green, $blue] = array_map(function (int $part): float {
            $part /= 255;

            return $part <= 0.04045 ? $part / 12.92 : (($part + 0.055) / 1.055) ** 2.4;
        }, $parts);

        return 0.2126 * $red + 0.7152 * $green + 0.0722 * $blue;
    }
}
