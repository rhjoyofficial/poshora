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

    public function set(): string
    {
        return implode(', ', array_map(fn (string $address, int $width) => "$address {$width}w", $this->files, array_keys($this->files)));
    }
}
