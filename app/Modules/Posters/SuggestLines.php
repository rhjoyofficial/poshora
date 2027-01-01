<?php

namespace App\Modules\Posters;

use App\Modules\Catalogue\Claims;
use App\Modules\Writing\DayBook;
use App\Modules\Writing\Tidy;
use App\Modules\Writing\Writer;
use App\Modules\Writing\WriterFailed;
use Throwable;

/** Three short lines for an ad picture. The seller takes one, changes it or writes an own one. */
final class SuggestLines
{
    private const MANY = 3;

    /** A hurry that we know nothing about is a lie. */
    private const HURRY = '/(?<![\p{L}\p{M}])(?:শেষ সুযোগ|সীমিত|আজই শেষ|শেষ হয়ে|শেষ হওয়ার|দেরি (?:করলে|না)|তাড়াতাড়ি|hurry|last chance|limited|ends (?:today|soon)|selling (?:out|fast)|only .{0,12}left)/iu';

    public function __construct(private readonly Writer $writer, private readonly DayBook $book) {}

    public static function isHurry(string $text): bool
    {
        return preg_match(self::HURRY, $text) === 1;
    }

    /**
     * @param  array<string, string>  $facts
     * @return list<string>
     *
     * @throws WriterFailed
     */
    public function __invoke(array $facts, int $personId): array
    {
        if (! $this->writer->isThere()) {
            throw new WriterFailed('off');
        }
        $entry = $this->book->begin('line', $personId);
        $read = $wrote = 0;
        $lines = [];

        try {
            // Once more if nothing of it could be used.
            for ($try = 0; $try < 2 && $lines === []; $try++) {
                $answer = $this->writer->lines($facts);
                [$read, $wrote] = [$read + $answer->read, $wrote + $answer->wrote];
                $lines = self::good($answer->fields['lines'] ?? null);
            }
            $lines === [] && throw new WriterFailed('odd');
        } catch (Throwable $e) {
            $this->book->end($entry, false, $read, $wrote);

            throw $e;
        }
        $this->book->end($entry, true, $read, $wrote);

        return $lines;
    }

    /** @return list<string> */
    private static function good(mixed $lines): array
    {
        $good = [];
        foreach (array_slice(is_array($lines) ? $lines : [], 0, self::MANY) as $line) {
            $line = is_string($line) ? Poster::clean(Tidy::text($line, 200)) : '';
            // A number would be a price, a size or a day that nobody checked.
            if ($line !== '' && mb_strlen($line) <= Poster::LINE && preg_match('/\p{N}/u', $line) !== 1 && ! self::isHurry($line) && Claims::in($line) === []) {
                $good[] = $line;
            }
        }

        return array_values(array_unique($good));
    }
}
