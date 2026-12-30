<?php

namespace App\Modules\Messages;

/** How many SMS a text costs, counted the way the networks do. */
final readonly class Parts
{
    /** One sign each in the plain alphabet of the networks. */
    private const PLAIN = "@£\$¥èéùìòÇ\nØø\rÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ !\"#¤%&'()*+,-./0123456789:;<=>?¡ABCDEFGHIJKLMNOPQRSTUVWXYZÄÖÑÜ§¿abcdefghijklmnopqrstuvwxyzäöñüà";

    /** These take the room of two. */
    private const DOUBLE = '^{}\\[~]|€';

    private function __construct(public int $signs, public int $parts) {}

    public static function of(string $text): self
    {
        $signs = mb_str_split($text);
        $plain = array_fill_keys(mb_str_split(self::PLAIN), 1) + array_fill_keys(mb_str_split(self::DOUBLE), 2);
        // One single Bangla letter changes the count of the whole text.
        $isPlain = array_all($signs, fn (string $sign) => isset($plain[$sign]));

        [$alone, $each] = $isPlain ? [160, 153] : [70, 67];
        $room = array_map(fn (string $sign) => $isPlain ? $plain[$sign] : (strlen($sign) === 4 ? 2 : 1), $signs);
        $all = array_sum($room);

        if ($all <= $alone) {
            return new self($all, 1);
        }

        $parts = 1;
        $used = 0;
        foreach ($room as $size) {
            // A sign that takes two places is never cut in half.
            if ($used + $size > $each) {
                $parts++;
                $used = 0;
            }
            $used += $size;
        }

        return new self($all, $parts);
    }
}
