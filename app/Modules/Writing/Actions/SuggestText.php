<?php

namespace App\Modules\Writing\Actions;

use App\Modules\Catalogue\Claims;
use App\Modules\Writing\DayBook;
use App\Modules\Writing\Tidy;
use App\Modules\Writing\Writer;
use App\Modules\Writing\WriterFailed;
use Throwable;

/** A text for one product. It is only shown: the seller puts it in, changes it and saves. */
final class SuggestText
{
    private const MOST = 1000;

    public function __construct(private readonly Writer $writer, private readonly DayBook $book) {}

    /** @param  array<string, string>  $facts */
    public function __invoke(array $facts, ?string $photo, int $personId): string
    {
        if (! $this->writer->isThere()) {
            throw new WriterFailed('off');
        }
        $entry = $this->book->begin('product', $personId);
        $read = $wrote = 0;
        $text = '';

        try {
            $without = [];
            // Once more if it says what the seller would have to prove.
            for ($try = 0; $try < 2; $try++) {
                $answer = $this->writer->product($facts, $photo, $without);
                [$read, $wrote] = [$read + $answer->read, $wrote + $answer->wrote];
                $text = Tidy::text($answer->text('description'), self::MOST);
                $without = Claims::flat(Claims::in($text));
                if ($without === []) {
                    break;
                }
            }
            $text = Tidy::withoutClaims($text);
            if ($text === '') {
                throw new WriterFailed('odd');
            }
        } catch (Throwable $e) {
            $this->book->end($entry, false, $read, $wrote);

            throw $e;
        }
        $this->book->end($entry, true, $read, $wrote);

        return $text;
    }
}
