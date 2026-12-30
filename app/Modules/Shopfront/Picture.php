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
     * How wide the picture is shown, for the browser to choose a file. Nobody sees the
     * difference between two and three dots on a phone, but everybody pays for the third.
     *
     * @param  string  $wide  width on a computer, as in CSS
     * @param  int  $phone  part of the screen on a phone, in percent
     * @param  float|null  $frame  width through height of the frame that cuts the picture
     */
    public function sizes(string $wide, int $phone, ?float $frame = null): string
    {
        // A wide picture in a narrow frame is drawn larger than the frame.
        $phone *= $frame === null ? 1 : max(1, $this->width / max($this->height, 1) / $frame);

        return "(min-width: 48rem) $wide, (min-resolution: 2.5dppx) ".(int) floor($phone * 0.6).'vw, '.(int) round($phone).'vw';
    }

    public function set(): string
    {
        return implode(', ', array_map(fn (string $address, int $width) => "$address {$width}w", $this->files, array_keys($this->files)));
    }
}
