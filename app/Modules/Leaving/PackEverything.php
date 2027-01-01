<?php

namespace App\Modules\Leaving;

use App\Modules\Calls\SoundStore;
use App\Modules\Catalogue\PhotoStore;
use App\Modules\Shops\Models\Shop;
use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use LogicException;
use RuntimeException;
use stdClass;
use ZipArchive;

/** Writes all data of the shop that is open now into one ZIP. */
final class PackEverything
{
    /** Bytes of pictures. More does not fit on a phone, and one shop must not fill our disk. */
    private const MOST_PICTURES = 2_147_483_648;

    /** @return int pictures that did not fit in */
    public function __invoke(Shop $shop, string $to): int
    {
        $folder = "$to.work";
        File::ensureDirectoryExists($folder);
        $zip = new ZipArchive;
        try {
            if ($zip->open("$to.part", ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('The file could not be made.');
            }
            $pictures = self::still(function () use ($folder): array {
                foreach (Everything::READABLE as $name => $question) {
                    /** @var array<string, string> $heads */
                    $heads = __("leaving.heads.$name");
                    self::sheet("$folder/$name.csv", array_values($heads), Everything::numbered($question, count($heads)), Everything::STATES[$name] ?? null);
                }
                foreach (Everything::tables() as $table) {
                    self::sheet("$folder/all-$table.csv", Everything::columns($table), Everything::question($table));
                }

                return self::pictures();
            });
            foreach (File::files($folder) as $file) {
                $name = $file->getFilename();
                $zip->addFile($file->getPathname(), str_starts_with($name, 'all-') ? 'all/'.substr($name, 4) : $name);
            }
            $left = $this->addPictures($zip, $pictures);
            $words = __('leaving.read_me', ['shop' => $shop->name, 'day' => now('Asia/Dhaka')->format('j/n/Y, g:i A')]).($left > 0 ? "\n\n".__('leaving.left_out', ['count' => $left]) : '')."\n";
            $zip->addFromString('READ-ME.txt', "\u{FEFF}".str_replace("\n", "\r\n", $words));
            if (! $zip->close()) {
                throw new RuntimeException('The file could not be written.');
            }
            File::move("$to.part", $to);

            return $left;
        } finally {
            File::deleteDirectory($folder);
            File::delete("$to.part");
        }
    }

    /**
     * Everything as it was at one moment, although the shop goes on selling.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private static function still(Closure $work): mixed
    {
        $outermost = DB::transactionLevel() === 0;

        return DB::transaction(function () use ($work, $outermost): mixed {
            // Can only be said first, so not inside somebody else's transaction.
            $outermost && DB::statement('set transaction isolation level repeatable read, read only');
            DB::statement("set local timezone = 'Asia/Dhaka'");

            return $work();
        });
    }

    /**
     * @param  list<string>  $heads
     * @param  array{int, string}|null  $state  the column with a state, and where its words are
     */
    private static function sheet(string $path, array $heads, string $question, ?array $state = null): void
    {
        $file = fopen($path, 'wb') ?: throw new RuntimeException('The file could not be made.');
        // Without this mark Excel shows Bangla as signs.
        fwrite($file, "\u{FEFF}");
        fputcsv($file, $heads, ',', '"', '', "\r\n");
        /** @var array<string, string> $words */
        $words = $state === null ? [] : __($state[1]);
        foreach (Everything::rows($question) as $row) {
            // Better no file than one in which a column is missing or stands under the wrong head.
            if (count($row) !== count($heads)) {
                throw new LogicException("A row does not fit its heads in $path.");
            }
            if ($state !== null) {
                $row[$state[0]] = $words[$row[$state[0]] ?? ''] ?? $row[$state[0]];
            }
            fputcsv($file, array_map(Everything::harmless(...), $row), ',', '"', '', "\r\n");
        }
        fclose($file);
    }

    /** @return array{open: list<string>, private: list<string>, sounds: list<string>} */
    private static function pictures(): array
    {
        $names = fn (string $question): array => array_values(array_map(fn (stdClass $row) => (string) $row->name, DB::select($question)));

        return [
            'open' => $names('select path as name from product_photos where shop_id = current_shop() union select picture from shop_fronts where shop_id = current_shop() and picture is not null
                union select logo from shop_fronts where shop_id = current_shop() and logo is not null union select path from shop_pictures where shop_id = current_shop()
                union select photo from posts where shop_id = current_shop() and photo is not null
                union select jsonb_path_query(sections, \'$[*].photo.path\') #>> \'{}\' from shop_fronts where shop_id = current_shop()
                union select photo from order_lines where shop_id = current_shop() and photo is not null
                union select jsonb_path_query(design, \'$.photo.path\') #>> \'{}\' from design_versions where shop_id = current_shop()
                union select jsonb_path_query(design, \'$.sections[*].photo.path\') #>> \'{}\' from design_versions where shop_id = current_shop()
                union select photo ->> \'path\' from design_turns where shop_id = current_shop() and photo ->> \'path\' is not null
                union select jsonb_path_query(draft, \'$.photo.path\') #>> \'{}\' from design_turns where shop_id = current_shop()
                union select jsonb_path_query(draft, \'$.sections[*].photo.path\') #>> \'{}\' from design_turns where shop_id = current_shop() order by 1'),
            'private' => $names('select name from return_photos where shop_id = current_shop() union select photo from chat_messages where shop_id = current_shop() and photo is not null
                union select photo from help_messages where shop_id = current_shop() and photo is not null union select jsonb_array_elements_text(photos) from reviews where shop_id = current_shop() order by 1'),
            'sounds' => $names('select name from call_sounds where shop_id = current_shop() and name is not null order by 1'),
        ];
    }

    /** @param array{open: list<string>, private: list<string>, sounds: list<string>} $pictures */
    private function addPictures(ZipArchive $zip, array $pictures): int
    {
        $left = 0;
        $room = self::MOST_PICTURES;
        $add = function (Filesystem $disk, string $file, string $as) use ($zip, &$left, &$room): void {
            if (! $disk->exists($file)) {
                return;
            }
            $size = $disk->size($file);
            if ($size > $room) {
                $left++;

                return;
            }
            $room -= $size;
            $zip->addFile($disk->path($file), $as);
            // A picture does not get smaller, so no time is spent on trying.
            $zip->setCompressionName($as, ZipArchive::CM_STORE);
        };
        foreach ($pictures['open'] as $name) {
            $add(Storage::disk('photos'), $name.'-'.PhotoStore::SIZES[0].'.webp', "photos/$name.webp");
        }
        foreach ($pictures['private'] as $name) {
            $add(Storage::disk('private_photos'), "$name.webp", "private-photos/$name.webp");
        }
        foreach ($pictures['sounds'] as $name) {
            $add(Storage::disk(SoundStore::DISK), $name, "calls/$name");
        }

        return $left;
    }
}
