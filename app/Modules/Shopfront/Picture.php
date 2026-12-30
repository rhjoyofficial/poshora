<?php

namespace App\Modules\Shopfront;

use App\Modules\Catalogue\PhotoStore;

/** A picture with its size, so the page does not jump while it loads. */
final class Picture
{
    /** @param array<int, string> $files width in pixels => address, the largest first */
    private function __construct(public readonly array $files, public readonly int $width, public readonly int $height) {}

    public static function of(string $path, int $width, int $height): self
    {
        $files = [];
        foreach (PhotoStore::SIZES as $side) {
            // The number in a file name is the longest side, and a small photo is never made larger.
            $scale = min(1, $side / max($width, $height, 1));
            $files[max(1, (int) round($width * $scale))] ??= PhotoStore::url($path, $side);
        }

        return new self($files, $width, $height);
    }

    public static function file(string $address, int $width, int $height): self
    {
        return new self([$width => $address], $width, $height);
    }

    public function large(): string
    {
        return (string) array_first($this->files);
    }

    public function small(): string
    {
        return (string) array_last($this->files);
    }

    /**
     * How wide the picture is drawn, for the browser to choose a file. Nobody sees the
     * difference between two and three dots on a phone, but everybody pays for the third.
     * So a phone is asked to take at least 1.4 dots of the photo for each dot of the layout.
     * It takes the next larger file, which is often twice that.
     *
     * @param  int  $wide  part of the screen on a computer, in percent
     * @param  int  $phone  part of the screen on a phone, in percent
     * @param  float|null  $frame  width through height of the frame that cuts the picture, null when nothing is cut
     * @param  float|null  $wideFrame  the same on a computer, when it is another one
     */
    public function sizes(int $wide, int $phone, ?float $frame, ?float $wideFrame = null): string
    {
        $phone = $this->drawn($phone, $frame);

        return implode(', ', [
            '(min-width: 48rem) '.round($this->drawn($wide, $wideFrame ?? $frame)).'vw',
            '(min-resolution: 2.9dppx) '.round($phone * 0.47).'vw',
            '(min-resolution: 2.5dppx) '.round($phone * 0.53).'vw',
            '(min-resolution: 1.9dppx) '.round($phone * 0.7).'vw',
            round($phone).'vw',
        ]);
    }

    /** A wide picture in a narrow frame is drawn larger than the frame, and its sides are cut off. */
    private function drawn(int $part, ?float $frame): float
    {
        return $frame === null ? $part : $part * max(1, $this->width / max($this->height, 1) / $frame);
    }

    public function set(): string
    {
        return implode(', ', array_map(fn (string $address, int $width) => "$address {$width}w", $this->files, array_keys($this->files)));
    }
}
