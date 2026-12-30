<?php

namespace App\Modules\Import\Sources;

use App\Modules\Catalogue\Http\ProductForm;
use App\Modules\Import\Found;
use App\Modules\Import\Kind;
use App\Support\Money;
use App\Support\StrangerSite;
use App\Support\Words;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use OpenSpout\Reader\XLSX\Reader;
use Throwable;
use ZipArchive;

/** A list in a file: our own sample, or the catalogue file that Facebook gives out. */
final class Sheet
{
    private const MOST_LINES = 3000;

    private const MOST_COLUMNS = 60;

    private const MOST_UNPACKED = 41_943_040;

    private const LONGEST_CELL = 20_000;

    private const MOST_TEXT = 8_388_608;

    private int $text = 0;

    /** The names a column may have, in small letters. The first one is what we write ourselves. */
    private const COLUMNS = [
        'name' => ['name', 'নাম', 'পণ্য', 'পণ্যের নাম', 'title', 'product', 'product name'],
        'text' => ['description', 'বিবরণ', 'বর্ণনা', 'details', 'rich_text_description'],
        'category' => ['category', 'ধরন', 'ক্যাটাগরি', 'product_type', 'type'],
        'colour' => ['colour', 'রঙ', 'রং', 'color'],
        'size' => ['size', 'মাপ', 'সাইজ'],
        'code' => ['code', 'কোড', 'sku', 'id', 'content_id'],
        'price' => ['price', 'দাম', 'বিক্রয় মূল্য', 'regular price', 'regular_price'],
        'offer' => ['offer price', 'অফার দাম', 'ছাড়ের দাম', 'sale_price', 'sale price'],
        'stock' => ['stock', 'স্টক', 'quantity', 'quantity_to_sell_on_facebook', 'inventory'],
        'said' => ['availability', 'stock status'],
        'photo' => ['photo', 'ছবি', 'photo link', 'image_link', 'image', 'images'],
        'photos' => ['more photos', 'আরও ছবি', 'additional_image_link'],
        'group' => ['group', 'item_group_id'],
    ];

    /**
     * @return array{list<Found>, string|null} what was found, and why it is not everything
     */
    public function read(UploadedFile $file): array
    {
        $path = (string) $file->getRealPath();
        $this->text = 0;
        $lines = file_get_contents($path, length: 4) === "PK\x03\x04" ? $this->fromExcel($path) : $this->fromText((string) file_get_contents($path));

        // Facebook puts lines of help above its own headings.
        $where = null;
        foreach (array_slice($lines, 0, 5, true) as $i => $line) {
            $where = $this->columns($line);
            if (isset($where['name'])) {
                break;
            }
            $where = null;
        }
        if ($where === null) {
            throw ValidationException::withMessages(['file' => __('import.sheet_names')]);
        }

        $groups = [];
        foreach (array_slice($lines, $i + 1) as $line) {
            $row = array_map(fn (int $column): string => $line[$column] ?? '', $where);
            if (implode('', $row) !== '') {
                // One product with many colours has one line for each.
                $groups[($row['group'] ?? '') !== '' ? "g\n{$row['group']}" : "n\n".mb_strtolower($row['name'])][] = $row;
            }
        }
        if ($groups === []) {
            throw ValidationException::withMessages(['file' => __('import.sheet_empty')]);
        }

        $found = [];
        foreach ($groups as $key => $rows) {
            array_push($found, ...$this->products((string) $key, $rows));
        }

        return [$found, count($lines) > self::MOST_LINES ? 'many' : null];
    }

    public static function sample(): string
    {
        $lines = [
            ['নাম', 'বিবরণ', 'ধরন', 'রঙ', 'মাপ', 'কোড', 'দাম', 'অফার দাম', 'স্টক', 'ছবি'],
            ['সুতি পাঞ্জাবি', 'নরম সুতি কাপড়, হাতে কাজ', 'পাঞ্জাবি', 'সাদা', 'M', 'PAN-W-M', '2550', '2350', '6', ''],
            ['সুতি পাঞ্জাবি', '', '', 'সাদা', 'L', 'PAN-W-L', '2550', '2350', '4', ''],
            ['ছাপা পাটের ব্যাগ', 'বাজার আর অফিস, দুই কাজেই চলে', 'ব্যাগ', '', '', 'BAG-01', '480', '', '', ''],
        ];

        // The mark at the start tells Excel that these are Bangla letters.
        return "\u{FEFF}".implode('', array_map(fn (array $line) => implode(',', array_map(fn (string $cell) => str_contains($cell, ',') ? "\"$cell\"" : $cell, $line))."\r\n", $lines));
    }

    /**
     * @param  list<string>  $line
     * @return array<string, int>
     */
    private function columns(array $line): array
    {
        $where = [];
        $names = array_map(fn (string $cell) => mb_strtolower(trim($cell, " *\u{FEFF}")), $line);
        foreach (self::COLUMNS as $column => $known) {
            foreach ($known as $name) {
                $at = array_search($name, $names, true);
                if ($at !== false) {
                    $where[$column] = (int) $at;

                    break;
                }
            }
        }

        return $where;
    }

    /**
     * @param  non-empty-list<array<string, string>>  $rows
     * @return list<Found>
     */
    private function products(string $key, array $rows): array
    {
        $get = fn (array $row, string $column): string => $row[$column] ?? '';
        $two = fn (array $row): string => $get($row, 'colour')."\n".$get($row, 'size');
        // Lines with one name but nothing that tells them apart are different products.
        if (count(array_unique(array_map($two, $rows))) < count($rows)) {
            return array_merge(...array_map(fn (int $i, array $row) => $this->products("$key\n$i\n".$get($row, 'code'), [$row]), array_keys($rows), $rows));
        }

        $first = fn (string $column): string => array_values(array_filter(array_map(fn (array $row) => $get($row, $column), $rows), fn (string $text) => $text !== ''))[0] ?? '';
        $colours = $first('colour') !== '';
        $kinds = $photos = $money = [];
        foreach ($rows as $row) {
            [$price, $said] = $this->money($get($row, 'price'));
            [$offer] = $this->money($get($row, 'offer'));
            $said !== null && $money[] = $said;
            $pieces = ProductForm::pieces($get($row, 'stock'));
            $word = ProductPages::stock($get($row, 'said'));
            $kinds[] = new Kind(
                $colours ? $get($row, 'colour') : $get($row, 'size'), $colours ? $get($row, 'size') : '', $get($row, 'code') ?: null,
                $price, $price !== null && $offer !== null && $offer < $price ? $offer : null, $pieces === 0 ? 'out' : ($pieces !== null ? 'in' : $word), $pieces ?: null,
            );
            foreach (preg_split('/[\s,|]+(?=https?:)/i', trim(substr($get($row, 'photo'), 0, 4000).' '.substr($get($row, 'photos'), 0, 4000))) ?: [] as $link) {
                $photos[] = StrangerSite::clean($link);
            }
        }
        $size = $colours ? $first('size') !== '' : false;

        return [Found::of($key, $first('name'), $first('text'), $this->lastOf($first('category')), $colours ? (string) trans('import.colour') : ($first('size') !== '' ? (string) trans('import.size') : null), $size ? (string) trans('import.size') : null,
            $kinds, array_values(array_filter($photos)), $money === [] ? null : (count(array_unique($money)) === 1 ? $money[0] : '?'))];
    }

    /** "Clothing > Men > Shirts" is about shirts. */
    private function lastOf(string $path): ?string
    {
        $steps = array_filter(array_map('trim', explode('>', $path)), fn (string $step) => $step !== '');

        return $steps === [] ? null : end($steps);
    }

    /** @return array{int|null, string|null} "690.00 BDT" is 69000 and BDT */
    private function money(string $text): array
    {
        $text = trim(str_replace(['৳', '/-'], '', substr($text, 0, 60)));
        if (preg_match('/^(?:([A-Za-z]{2,4})\.?\s*)?([^A-Za-z]+?)(?:\s*([A-Za-z]{2,4})\.?)?$/u', $text, $part) !== 1) {
            return [null, null];
        }
        $word = strtoupper($part[1] !== '' ? $part[1] : ($part[3] ?? ''));

        return [Money::read($part[2]), $word === '' ? null : (in_array($word, ['BDT', 'TK', 'TAKA'], true) ? 'BDT' : $word)];
    }

    /** @return list<list<string>> */
    private function fromText(string $text): array
    {
        $text = match (true) {
            str_starts_with($text, "\xFF\xFE") => mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16LE'),
            str_starts_with($text, "\xFE\xFF") => mb_convert_encoding(substr($text, 2), 'UTF-8', 'UTF-16BE'),
            default => preg_replace('/^\xEF\xBB\xBF/', '', $text) ?? '',
        };
        if ($text === '' || ! mb_check_encoding((string) $text, 'UTF-8') || str_contains((string) $text, "\0")) {
            throw ValidationException::withMessages(['file' => __('import.sheet_kind')]);
        }
        $head = strtok((string) $text, "\r\n") ?: '';
        $by = array_search(max($many = [',' => substr_count($head, ','), ';' => substr_count($head, ';'), "\t" => substr_count($head, "\t")]), $many, true);

        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return [];
        }
        fwrite($stream, (string) $text);
        rewind($stream);
        $lines = [];
        while (count($lines) <= self::MOST_LINES && ($line = fgetcsv($stream, null, (string) $by, '"', '')) !== false) {
            $lines[] = $this->line($line);
        }
        fclose($stream);

        return $lines;
    }

    /** Unpacks it once into nothing, only to count. Stops as soon as it is too much. */
    private static function unpacked(ZipArchive $zip): int
    {
        $size = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stream = $zip->getStreamIndex($i);
            while ($stream !== false && ! feof($stream) && $size <= self::MOST_UNPACKED) {
                $part = fread($stream, 65_536);
                if ($part === false || $part === '') {
                    break;
                }
                $size += strlen($part);
            }
            is_resource($stream) && fclose($stream);
        }

        return $size;
    }

    /** @return list<list<string>> */
    private function fromExcel(string $path): array
    {
        $wrong = ValidationException::withMessages(['file' => __('import.sheet_kind')]);
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw $wrong;
        }
        // A small file can hold a mountain, and what it says about its size can be a lie.
        $fits = $zip->numFiles < 1000 && self::unpacked($zip) <= self::MOST_UNPACKED;
        $zip->close();
        if (! $fits) {
            throw ValidationException::withMessages(['file' => __('import.sheet_large')]);
        }

        $reader = new Reader;
        try {
            $reader->open($path);
            $lines = [];
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $lines[] = $this->line($row->toArray());
                    if (count($lines) > self::MOST_LINES) {
                        break;
                    }
                }

                break;
            }

            return $lines;
        } catch (ValidationException $e) {
            throw $e;
        } catch (Throwable) {
            throw $wrong;
        } finally {
            $reader->close();
        }
    }

    /**
     * @param  array<mixed>  $cells
     * @return list<string>
     */
    private function line(array $cells): array
    {
        $line = [];
        for ($i = 0; $i < min(self::MOST_COLUMNS, count($cells) === 0 ? 0 : max(array_keys($cells)) + 1); $i++) {
            $cell = $cells[$i] ?? null;
            $text = is_float($cell) ? rtrim(rtrim(number_format($cell, 4, '.', ''), '0'), '.') : (is_scalar($cell) && ! is_bool($cell) ? (string) $cell : '');
            $line[] = $text = trim(Words::clean(mb_strcut($text, 0, self::LONGEST_CELL, 'UTF-8'), true));
            $this->text += strlen($text);
        }
        // One long text can stand in a thousand cells and cost nothing in the file.
        if ($this->text > self::MOST_TEXT) {
            throw ValidationException::withMessages(['file' => __('import.sheet_large')]);
        }

        return $line;
    }
}
