<?php

namespace App\Support\Sheets;

use App\Support\Words;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\XLSX\Reader;
use Throwable;

/** Reads an Excel or text list of a stranger into plain lines, within limits that a small server can bear. */
final class SheetFile
{
    private const MOST_COLUMNS = 60;

    private const LONGEST_CELL = 20_000;

    private const MOST_TEXT = 8_388_608;

    /** Cells of a text file. Each one takes room, also when nothing stands in it. */
    private const MOST_CELLS = 500_000;

    private int $text = 0;

    private function __construct(private readonly int $most) {}

    /**
     * @param  int  $most  reading stops after this many lines
     * @return list<list<string>>
     *
     * @throws SheetFault
     */
    public static function lines(string $path, int $most): array
    {
        $file = new self($most);

        return file_get_contents($path, length: 4) === "PK\x03\x04" ? $file->fromExcel($path) : $file->fromText((string) file_get_contents($path));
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
            throw new SheetFault('kind');
        }
        $head = strtok((string) $text, "\r\n") ?: '';
        $by = array_search(max($many = [',' => substr_count($head, ','), ';' => substr_count($head, ';'), "\t" => substr_count($head, "\t")]), $many, true);
        if (substr_count((string) $text, (string) $by) > self::MOST_CELLS) {
            throw new SheetFault('large');
        }

        $stream = fopen('php://temp', 'r+');
        if ($stream === false) {
            return [];
        }
        fwrite($stream, (string) $text);
        rewind($stream);
        $lines = [];
        while (count($lines) < $this->most && ($line = fgetcsv($stream, null, (string) $by, '"', '')) !== false) {
            $lines[] = $this->line($line);
        }
        fclose($stream);

        return $lines;
    }

    /** @return list<list<string>> */
    private function fromExcel(string $path): array
    {
        $why = Workbook::wrong($path);
        if ($why !== null) {
            throw new SheetFault($why);
        }

        $reader = new Reader;
        try {
            $reader->open($path);
            $lines = [];
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $lines[] = $this->line(array_map(
                        // Of a formula the last result counts, as it stood on the screen of the one who saved it.
                        fn (Cell $cell) => $cell instanceof FormulaCell ? $cell->getComputedValue() : $cell->getValue(), $row->cells,
                    ));
                    if (count($lines) >= $this->most) {
                        break;
                    }
                }

                break;
            }

            return $lines;
        } catch (SheetFault $e) {
            throw $e;
        } catch (Throwable) {
            throw new SheetFault('kind');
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
            throw new SheetFault('large');
        }

        return $line;
    }
}
