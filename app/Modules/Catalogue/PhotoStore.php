<?php

namespace App\Modules\Catalogue;

use App\Support\Tenancy\Tenant;
use Closure;
use GdImage;
use Illuminate\Cache\Limiters\LimiterTimeoutException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

/**
 * Takes a photo and writes new files from its picture alone. Whatever else was
 * in the file (the place it was taken, a hidden script) does not come along.
 */
final class PhotoStore
{
    /** Longest side: for a computer, the width of a phone, half a phone, and small lists. */
    public const SIZES = [1200, 800, 480, 320];

    /** For the browser tab and the home screen of a phone. */
    public const ICON = 180;

    /** The longest side of an ad. It is kept under the name of the largest size. */
    public const WHOLE = 1920;

    private const MOST_PIXELS = 25_000_000;

    public const OPEN_AT_ONCE = 4;

    /** So that one shop never has all the places. */
    public const OPEN_OF_ONE = 2;

    /** Seconds, for each of the two. Only the helpers for files (server/fpm.conf) may wait a while: whoever keeps one of the others busy keeps buyers waiting. */
    private const WAIT = ['page' => 2, 'files' => 10, 'worker' => 25];

    /** Parts of a picture that comes in steps. Ours have about ten. Each one is a walk over the whole picture. A large file may have more: what looks like one turns up by chance, as in the film behind a photo. */
    private const MOST_STEPS = 100;

    /** No page runs longer than this (server/fpm.conf), so a place is never given to a second one while the first still works. */
    private const LONGEST = 95;

    private const KINDS = [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP];

    /** @return array{path: string, width: int, height: int}|null null if this is not a photo we can use */
    public function put(UploadedFile $file, int $most = self::SIZES[0]): ?array
    {
        return $this->open($file, fn (GdImage $picture, int $turn) => $this->keep($picture, $turn, $most));
    }

    /** @return array{path: string, width: int, height: int} */
    private function keep(GdImage $picture, int $turn, int $most): array
    {
        $path = Str::lower(Str::random(32));
        $size = [];

        foreach (self::SIZES as $side) {
            $small = $this->upright($this->fit($picture, $side === self::SIZES[0] ? $most : $side), $turn);
            $size[] = [imagesx($small), imagesy($small)];
            ob_start();
            imagewebp($small, null, $side === self::SIZES[0] && $most === self::WHOLE ? 92 : 80);
            Storage::disk('photos')->put("$path-$side.webp", (string) ob_get_clean());
        }

        return ['path' => $path, 'width' => $size[0][0], 'height' => $size[0][1]];
    }

    /**
     * A logo: what was see-through stays so, and a square one is made for the browser tab.
     *
     * @return array{path: string, width: int, height: int}|null
     */
    public function sign(UploadedFile $file): ?array
    {
        return $this->open($file, $this->keepSign(...));
    }

    /** @return array{path: string, width: int, height: int} */
    private function keepSign(GdImage $picture, int $turn): array
    {
        $path = Str::lower(Str::random(32));
        $size = [];
        foreach (self::SIZES as $side) {
            $small = $this->upright($this->fit($picture, $side, clear: true), $turn);
            $size[] = [imagesx($small), imagesy($small)];
            ob_start();
            imagewebp($small, null, 90);
            Storage::disk('photos')->put("$path-$side.webp", (string) ob_get_clean());
        }

        $icon = $this->sheet(self::ICON, self::ICON, clear: false);
        $inside = $this->upright($this->fit($picture, self::ICON, clear: true), $turn);
        imagealphablending($icon, true);
        imagecopy($icon, $inside, intdiv(self::ICON - imagesx($inside), 2), intdiv(self::ICON - imagesy($inside), 2), 0, 0, imagesx($inside), imagesy($inside));
        ob_start();
        imagepng($icon);
        Storage::disk('photos')->put(self::icon($path), (string) ob_get_clean());

        return ['path' => $path, 'width' => $size[0][0], 'height' => $size[0][1]];
    }

    private static function icon(string $path): string
    {
        return "$path-icon.png";
    }

    public static function iconUrl(string $path): string
    {
        return Storage::disk('photos')->url(self::icon($path));
    }

    /** The picture alone, not in our folder of product photos. Null if this is not a photo. */
    public function small(UploadedFile $file, int $side = 800): ?string
    {
        return $this->open($file, function (GdImage $picture, int $turn) use ($side): string {
            ob_start();
            imagewebp($this->upright($this->fit($picture, $side), $turn), null, 80);

            return (string) ob_get_clean();
        });
    }

    /** One of our own files. Null if it is gone. */
    public function bytes(string $path, int $side): ?string
    {
        // The disk throws for a file that is not there.
        return Storage::disk('photos')->exists("$path-$side.webp") ? Storage::disk('photos')->get("$path-$side.webp") : null;
    }

    /** The largest one, for a company that does not take ours. Null if it is gone. */
    public function jpeg(string $path): ?string
    {
        $bytes = $this->bytes($path, self::SIZES[0]);
        $picture = $bytes === null ? false : @imagecreatefromstring($bytes);
        if ($picture === false) {
            return null;
        }
        $sheet = $this->sheet(imagesx($picture), imagesy($picture), clear: false);
        imagealphablending($sheet, true);
        imagecopy($sheet, $picture, 0, 0, 0, 0, imagesx($picture), imagesy($picture));
        ob_start();
        imagejpeg($sheet, null, 92);

        return (string) ob_get_clean();
    }

    public function drop(string $path): void
    {
        Storage::disk('photos')->delete([self::icon($path), ...array_map(fn (int $side) => "$path-$side.webp", self::SIZES)]);
    }

    public static function url(string $path, int $side): string
    {
        return Storage::disk('photos')->url("$path-$side.webp");
    }

    /** Looks without opening the picture, so it costs little. */
    public static function isPhoto(string $name): bool
    {
        // The size is in the first bytes. Looking there first means a small file
        // that opens into a giant picture is never opened.
        $about = @getimagesize($name);
        if ($about === false || ! in_array($about[2], self::KINDS, true)) {
            return false;
        }
        // For a PNG it reads a fixed place. A made-up part before the real head would say "10 x 10" there.
        if ($about[2] === IMAGETYPE_PNG && file_get_contents($name, length: 8, offset: 8) !== "\0\0\0\x0dIHDR") {
            return false;
        }
        [$width, $height] = $about[2] === IMAGETYPE_JPEG ? self::sizeOfWhole((string) file_get_contents($name)) : $about;

        return $width > 0 && $height > 0 && $width * $height <= self::MOST_PIXELS;
    }

    /**
     * A photo of 25 million dots takes 200 MB while it is open. So only a few are open at the same time, over all
     * shops. Whoever comes then waits a little, and after that is told to try again.
     *
     * @template T
     *
     * @param  Closure(GdImage, int): T  $work
     * @return T|null null if this is not a photo
     */
    private function open(UploadedFile $file, Closure $work): mixed
    {
        // Most wrong files are found here, without waiting.
        $name = $file->getRealPath();
        if ($name === false || ! self::isPhoto($name)) {
            return null;
        }

        try {
            $shop = app(Tenant::class)->shopId() ?? 0;

            return $this->place("photos-open:$shop:", self::OPEN_OF_ONE, self::LONGEST + self::WAIT['worker'], fn (): mixed => $this->place('photos-open', self::OPEN_AT_ONCE, self::LONGEST, function () use ($file, $work): mixed {
                $picture = $this->read($file);

                return $picture === null ? null : $work($picture, $this->turned($file));
            }));
        } catch (LimiterTimeoutException) {
            throw new ServiceUnavailableHttpException(5);
        }
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function place(string $name, int $many, int $seconds, Closure $work): mixed
    {
        $who = request()->route() === null ? 'worker' : (request()->server('POOL') === 'files' ? 'files' : 'page');

        return Cache::funnel($name)->limit($many)->releaseAfter($seconds)->block(self::WAIT[$who])->then($work);
    }

    private function read(UploadedFile $file): ?GdImage
    {
        $name = $file->getRealPath();

        return $name !== false && self::isPhoto($name) ? (@imagecreatefromstring((string) file_get_contents($name)) ?: null) : null;
    }

    /**
     * A JPEG that broke off on the way still opens, with a grey lower part and no
     * warning. A whole one has an end mark after the picture. Small pictures in
     * the head of the file have such a mark too, so the head is skipped first.
     *
     * Only parts that every reader takes for the same are let through. With others a file can
     * show one size here and another one to the program that opens it.
     *
     * @return array{int, int} nothing by nothing when it is not whole
     */
    private static function sizeOfWhole(string $jpeg): array
    {
        $size = null;
        for ($at = 2; $at + 4 <= strlen($jpeg) && $jpeg[$at] === "\xFF"; $at += $length + 2) {
            $part = ord($jpeg[$at + 1]);
            if ($part === 0xDA) {
                $isWhole = strpos($jpeg, "\xFF\xD9", $at) !== false && substr_count($jpeg, "\xFF\xDA", $at) <= self::MOST_STEPS + intdiv(strlen($jpeg), 32768);

                return $size !== null && $isWhole ? $size : [0, 0];
            }
            if ($part === 0xFF) {
                $length = -1;

                continue;
            }
            $length = (ord($jpeg[$at + 2]) << 8) + ord($jpeg[$at + 3]);
            $isSize = $part >= 0xC0 && $part <= 0xCF && ! in_array($part, [0xC4, 0xC8, 0xCC], true);
            $isOther = in_array($part, [0xC4, 0xCC, 0xDB, 0xDD, 0xFE], true) || ($part >= 0xE0 && $part <= 0xEF);
            if ($length < 2 || (! $isSize && ! $isOther) || ($isSize && ($size !== null || strlen($jpeg) < $at + 9))) {
                return [0, 0];
            }
            if ($isSize) {
                $size = [(ord($jpeg[$at + 7]) << 8) + ord($jpeg[$at + 8]), (ord($jpeg[$at + 5]) << 8) + ord($jpeg[$at + 6])];
            }
        }

        return [0, 0];
    }

    /** Phones store a standing photo lying down, with a mark (1 to 8) that says how to turn it. */
    private function turned(UploadedFile $file): int
    {
        $about = @exif_read_data((string) $file->getRealPath());
        $mark = is_array($about) ? ($about['Orientation'] ?? 1) : 1;

        return is_int($mark) ? $mark : 1;
    }

    private function upright(GdImage $picture, int $mark): GdImage
    {
        $angle = [3 => 180, 4 => 180, 5 => -90, 6 => -90, 7 => 90, 8 => 90][$mark] ?? 0;
        $turned = $angle === 0 ? $picture : (imagerotate($picture, $angle, 0) ?: $picture);

        if (in_array($mark, [2, 4, 5, 7], true)) {
            imageflip($turned, IMG_FLIP_HORIZONTAL);
        }

        return $turned;
    }

    private function fit(GdImage $picture, int $side, bool $clear = false): GdImage
    {
        [$width, $height] = [imagesx($picture), imagesy($picture)];
        $scale = min(1, $side / max($width, $height));
        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));

        $small = $this->sheet($w, $h, $clear);
        imagecopyresampled($small, $picture, 0, 0, 0, 0, $w, $h, $width, $height);

        return $small;
    }

    /**
     * @param  int<1, max>  $width
     * @param  int<1, max>  $height
     */
    private function sheet(int $width, int $height, bool $clear): GdImage
    {
        $sheet = imagecreatetruecolor($width, $height);
        imagesavealpha($sheet, $clear);
        // Written over, not mixed, or what is see-through becomes black.
        imagealphablending($sheet, ! $clear);
        imagefill($sheet, 0, 0, (int) imagecolorallocatealpha($sheet, 255, 255, 255, $clear ? 127 : 0));

        return $sheet;
    }
}
