<?php

namespace App\Modules\Catalogue;

use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Takes a photo and writes new files from its picture alone. Whatever else was
 * in the file (the place it was taken, a hidden script) does not come along.
 */
final class PhotoStore
{
    /** Longest side: the large one for a computer, then phones, then small lists. */
    public const SIZES = [1200, 640, 320];

    private const MOST_PIXELS = 25_000_000;

    private const KINDS = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];

    /** @return array{path: string, width: int, height: int}|null null if this is not a photo we can use */
    public function put(UploadedFile $file): ?array
    {
        $picture = $this->read($file);

        if ($picture === null) {
            return null;
        }

        $path = Str::lower(Str::random(32));
        $size = [];

        foreach (self::SIZES as $side) {
            $small = $this->fit($picture, $side);
            $size[] = [imagesx($small), imagesy($small)];
            ob_start();
            imagewebp($small, null, 80);
            Storage::disk('photos')->put("$path-$side.webp", (string) ob_get_clean());
        }

        return ['path' => $path, 'width' => $size[0][0], 'height' => $size[0][1]];
    }

    public function drop(string $path): void
    {
        Storage::disk('photos')->delete(array_map(fn (int $side) => "$path-$side.webp", self::SIZES));
    }

    public static function url(string $path, int $side): string
    {
        return Storage::disk('photos')->url("$path-$side.webp");
    }

    private function read(UploadedFile $file): ?GdImage
    {
        $name = $file->getRealPath();
        // The size is in the first bytes. Looking there first means a small file
        // that opens into a giant picture is never opened.
        $about = $name === false ? false : @getimagesize($name);

        if ($about === false || ! in_array($about[2], self::KINDS, true)
            || $about[0] < 1 || $about[1] < 1 || $about[0] * $about[1] > self::MOST_PIXELS) {
            return null;
        }

        return @imagecreatefromstring((string) file_get_contents((string) $name)) ?: null;
    }

    private function fit(GdImage $picture, int $side): GdImage
    {
        [$width, $height] = [imagesx($picture), imagesy($picture)];
        $scale = min(1, $side / max($width, $height));
        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));

        $small = imagecreatetruecolor($w, $h);
        imagefill($small, 0, 0, (int) imagecolorallocate($small, 255, 255, 255));
        imagecopyresampled($small, $picture, 0, 0, 0, 0, $w, $h, $width, $height);

        return $small;
    }
}
