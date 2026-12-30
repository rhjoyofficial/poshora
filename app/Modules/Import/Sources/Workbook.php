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
    private const MOST_CELLS = 1_000_000;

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
        $cells = 0;
        foreach ($names as $name) {
            $why = self::part("zip://$path#$name", $cells);
            if ($why !== null) {
                return $why;
            }
        }

        return null;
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

    /** @return 'kind'|'large'|null */
    private static function part(string $address, int &$cells): ?string
    {
        $before = libxml_use_internal_errors(true);
        $xml = @XMLReader::open($address, null, LIBXML_NONET | LIBXML_COMPACT);
        $why = null;
        $column = $text = 0;

        // A part that is no XML ends here at once. The library stops at the same place.
        while ($xml instanceof XMLReader && $why === null && @$xml->read()) {
            if ($xml->nodeType === XMLReader::DOC_TYPE) {
                $why = 'kind';
            } elseif ($xml->nodeType === XMLReader::ELEMENT && in_array($xml->localName, ['row', 'c', 'si', 'comment'], true)) {
                $text = 0;
                if ($xml->localName === 'row' || $xml->localName === 'c') {
                    $width = $xml->localName === 'row' ? self::span((string) $xml->getAttribute('spans')) : self::column((string) $xml->getAttribute('r'), $column + 1);
                    $cells += $xml->localName === 'row' ? $width : max(1, $width - $column);
                    $column = $xml->localName === 'row' ? 0 : $width;
                    $why = $width > self::MOST_COLUMNS || $cells > self::MOST_CELLS ? 'large' : null;
                }
            } elseif (in_array($xml->nodeType, [XMLReader::TEXT, XMLReader::CDATA, XMLReader::SIGNIFICANT_WHITESPACE], true)) {
                $text += strlen($xml->value);
                $why = $text > self::LONGEST_TEXT ? 'large' : null;
            }
        }

        $xml instanceof XMLReader && $xml->close();
        libxml_clear_errors();
        libxml_use_internal_errors($before);

        return $why;
    }

    /** "1:12" is twelve wide. */
    private static function span(string $spans): int
    {
        preg_match_all('/\d++/', substr($spans, 0, 100), $ends);

        return max([1, ...array_map(fn (string $end) => strlen($end) > 7 ? PHP_INT_MAX >> 1 : (int) $end, $ends[0])]);
    }

    /** "AB7" stands in column 28. */
    private static function column(string $place, int $next): int
    {
        $letters = strlen((string) strpbrk($place, '0123456789')) > 0 ? strtoupper(substr($place, 0, strcspn($place, '0123456789'))) : '';
        if ($letters === '') {
            return $next;
        }
        if (strlen($letters) > 3) {
            return PHP_INT_MAX >> 1;
        }

        return array_reduce(str_split($letters), fn (int $sum, string $letter) => $sum * 26 + ord($letter) - 64, 0);
    }
}
