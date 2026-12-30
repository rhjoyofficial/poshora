<?php

namespace App\Modules\Import\Sources;

use XMLReader;
use ZipArchive;

/**
 * Looks through an Excel file of a stranger before the reader of the library gets it. A
 * small file can unpack to a mountain, and one short line can ask for millions of cells.
 */
final class Workbook
{
    private const MOST_FILES = 1000;

    private const MOST_UNPACKED = 41_943_040;

    private const MOST_COLUMNS = 1000;

    /** All cells the library would make room for, the empty ones too. */
    private const MOST_CELLS = 500_000;

    /** Everything that is no cell and stands in none: styles, shared texts, names of sheets. The library keeps each of them. */
    private const MOST_PARTS = 200_000;

    /** Values, formulas, texts and how they look. One cell or shared text holds a few of them, a file a few for each cell. */
    private const MOST_INSIDE = 1000;

    private const MOST_SMALL = 1_000_000;

    /** How one piece of a text looks. */
    private const LOOKS = ['r', 'rPr', 'b', 'i', 'u', 'strike', 'sz', 'color', 'rFont', 'family', 'scheme', 'charset', 'vertAlign'];

    private const MOST_IN_A_ROW = 67_108_864;

    /** Excel itself allows 32,767 letters in one cell. */
    private const LONGEST_TEXT = 131_072;

    /** @return 'kind'|'large'|null null if it can be read */
    public static function wrong(string $path): ?string
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            return 'kind';
        }
        $names = [];
        $fits = $zip->numFiles < self::MOST_FILES && self::unpacked($zip) <= self::MOST_UNPACKED;
        for ($i = 0; $fits && $i < $zip->numFiles; $i++) {
            $names[] = (string) $zip->getNameIndex($i);
        }
        $zip->close();
        if (! $fits) {
            return 'large';
        }

        // Which part is a sheet stands inside the file, so every part is looked at.
        $sum = ['cells' => 0, 'parts' => 0, 'small' => 0, 'longest' => 0, 'fullest' => 0];
        foreach ($names as $name) {
            $why = self::part("zip://$path#$name", $sum);
            if ($why !== null) {
                return $why;
            }
        }

        // One text can stand in every cell of a row, and a row is held as a whole.
        return $sum['longest'] * $sum['fullest'] > self::MOST_IN_A_ROW ? 'large' : null;
    }

    /** What the file says about its own size can be a lie, so it is counted. */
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

    /**
     * @param  array{cells: int, parts: int, small: int, longest: int, fullest: int}  $sum
     * @return 'kind'|'large'|null
     */
    private static function part(string $address, array &$sum): ?string
    {
        $before = libxml_use_internal_errors(true);
        $xml = @XMLReader::open($address, null, LIBXML_NONET | LIBXML_COMPACT);
        $why = $inside = null;
        // How wide every row is made, because the sheet says so at its beginning.
        $usual = $column = $here = $text = $held = 0;

        // A part that is no XML ends here at once. The library stops at the same place.
        while ($xml instanceof XMLReader && $why === null && @$xml->read()) {
            if ($xml->nodeType === XMLReader::DOC_TYPE) {
                $why = 'kind';
            } elseif ($xml->nodeType === XMLReader::ELEMENT) {
                $width = 0;
                if ($xml->localName === 'dimension') {
                    if (preg_match('/^([A-Z]{1,4}\d{1,7})(?::([A-Z]{1,4}\d{1,7}))?$/D', (string) $xml->getAttribute('ref'), $ends) !== 1) {
                        $why = 'kind';

                        break;
                    }
                    $width = $usual = max($usual, self::column($ends[1], 1), self::column($ends[2] ?? '', 1));
                } elseif ($xml->localName === 'row') {
                    $spans = (string) $xml->getAttribute('spans');
                    if ($spans !== '' && preg_match('/^\d{1,9}:\d{1,9}(?: \d{1,9}:\d{1,9})*$/D', $spans) !== 1) {
                        $why = 'kind';

                        break;
                    }
                    $width = max(1, $usual, ...array_map(intval(...), preg_split('/[: ]/', $spans) ?: []));
                    $sum['cells'] += $width;
                    $column = $here = 0;
                } elseif ($xml->localName === 'c') {
                    $width = self::column((string) $xml->getAttribute('r'), $column + 1);
                    $sum['cells'] += max(1, $width - $column);
                    $sum['fullest'] = max($sum['fullest'], ++$here);
                    $column = $width;
                } elseif (! in_array($xml->localName, ['v', 'f', 'is', 't', ...($inside === null ? [] : self::LOOKS)], true)) {
                    $sum['parts']++;
                } else {
                    $sum['small']++;
                    $held++;
                }
                if ($inside === null && ! $xml->isEmptyElement && in_array($xml->localName, ['c', 'si', 'comment'], true)) {
                    [$inside, $text, $held] = [$xml->depth, 0, 0];
                }
                $why = $width > self::MOST_COLUMNS || $sum['cells'] > self::MOST_CELLS || $sum['parts'] > self::MOST_PARTS
                    || $sum['small'] > self::MOST_SMALL || ($inside !== null && $held > self::MOST_INSIDE) ? 'large' : null;
            } elseif ($xml->nodeType === XMLReader::END_ELEMENT) {
                $inside = $inside === $xml->depth ? null : $inside;
            } elseif (in_array($xml->nodeType, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::WHITESPACE, XMLReader::SIGNIFICANT_WHITESPACE], true)) {
                $text = ($inside === null ? 0 : $text) + strlen($xml->value);
                $sum['longest'] = max($sum['longest'], $text);
                $why = $text > self::LONGEST_TEXT ? 'large' : null;
            }
        }

        $xml instanceof XMLReader && $xml->close();
        libxml_clear_errors();
        libxml_use_internal_errors($before);

        return $why;
    }

    /** "AB7" stands in column 28. */
    private static function column(string $place, int $next): int
    {
        if (preg_match('/^([A-Za-z]++)\d/', $place, $part) !== 1) {
            return $next;
        }
        $letters = strtoupper($part[1]);
        if (strlen($letters) > 3) {
            return PHP_INT_MAX >> 1;
        }

        return array_reduce(str_split($letters), fn (int $sum, string $letter) => $sum * 26 + ord($letter) - 64, 0);
    }
}
