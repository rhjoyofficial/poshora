<?php

namespace App\Modules\Signs;

use App\Modules\Writing\WriterFailed;

/** Draws four plain shapes on this computer, so the page can be tried without an account and without cost. */
final class PracticeSigns implements SignMaker
{
    private const SIDE = 1024;

    public function isThere(): bool
    {
        return true;
    }

    public function draw(string $about, string $colour): Drawn
    {
        self::badDay($about);
        $files = array_map(fn (int $which): string => self::shape($which, $colour), [0, 1, 2, 3]);

        return new Drawn(str_contains($about, 'practice two') ? [$files[0], 'no picture', $files[2], ''] : $files, 60, 4000);
    }

    public function scenes(string $about): Drawn
    {
        self::badDay($about);

        return new Drawn([self::scene([214, 224, 221], [160, 176, 170]), str_contains($about, 'practice one') ? 'no picture' : self::scene([226, 214, 198], [150, 118, 88])], 60, 3000);
    }

    /** Words that let us see what happens on a bad day. */
    private static function badDay(string $about): void
    {
        foreach (['away', 'busy', 'refused'] as $why) {
            if (str_contains($about, "practice $why")) {
                throw new WriterFailed($why);
            }
        }
    }

    /**
     * A wall and a table.
     *
     * @param  array{int<0, 255>, int<0, 255>, int<0, 255>}  $wall
     * @param  array{int<0, 255>, int<0, 255>, int<0, 255>}  $table
     */
    private static function scene(array $wall, array $table): string
    {
        $picture = imagecreatetruecolor(1024, 1536);
        imagefill($picture, 0, 0, (int) imagecolorallocate($picture, ...$wall));
        imagefilledrectangle($picture, 0, 1050, 1023, 1535, (int) imagecolorallocate($picture, ...$table));
        ob_start();
        imagejpeg($picture, null, 88);

        return (string) ob_get_clean();
    }

    private static function shape(int $which, string $colour): string
    {
        $picture = imagecreatetruecolor(self::SIDE, self::SIDE);
        imagesavealpha($picture, true);
        imagealphablending($picture, false);
        $nothing = (int) imagecolorallocatealpha($picture, 0, 0, 0, 127);
        imagefill($picture, 0, 0, $nothing);
        // A true colour picture takes the number as it is.
        $ink = (int) hexdec(ltrim($colour, '#'));
        match ($which) {
            0 => [imagefilledellipse($picture, 512, 512, 560, 560, $ink), imagefilledellipse($picture, 600, 430, 360, 360, $nothing)],
            1 => array_map(fn (int $at) => imagefilledrectangle($picture, 250, $at, 774, $at + 70, $ink), [260, 390, 520, 650]),
            2 => [imagefilledpolygon($picture, [512, 220, 804, 512, 512, 804, 220, 512], $ink), imagefilledpolygon($picture, [512, 390, 634, 512, 512, 634, 390, 512], $nothing)],
            default => array_map(fn (array $at) => imagefilledellipse($picture, $at[0], $at[1], 240, 240, $ink), [[390, 390], [634, 390], [390, 634], [634, 634]]),
        };
        ob_start();
        imagepng($picture);

        return (string) ob_get_clean();
    }
}
