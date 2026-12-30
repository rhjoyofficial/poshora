<?php

namespace App\Modules\Beginning\Actions;

use App\Modules\Beginning\Draft;
use App\Modules\Beginning\Kind;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Writing\DayBook;
use App\Modules\Writing\Tidy;
use App\Modules\Writing\Writer;
use App\Modules\Writing\WriterFailed;
use App\Modules\Writing\Written;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Makes a first shop out of what the owner said. There is always an answer: without a writer it comes from our own list. */
final class DraftShop
{
    public function __construct(private readonly Writer $writer, private readonly DayBook $book) {}

    public function __invoke(string $name, string $about, ?Kind $kind, int $personId): Draft
    {
        $tapped = $kind;
        $kind ??= Kind::in($about) ?? Kind::Other;
        if ($about === '' || ! $this->writer->isThere()) {
            return Draft::ofKind($kind);
        }

        try {
            $entry = $this->book->begin('shop', $personId);
        } catch (ValidationException) {
            // Enough for today. The owner still gets a shop.
            return Draft::ofKind($kind);
        }

        $answer = null;
        $draft = null;
        try {
            $answer = $this->writer->shop(['shop' => $name, 'what_the_seller_said' => $about, 'kind_that_was_tapped' => $tapped === null || $tapped === Kind::Other ? '' : $tapped->value]);
            $draft = $this->read($answer, $kind);
        } catch (WriterFailed) {
            // It has written down why.
        } finally {
            $this->book->end($entry, $draft !== null, $answer->read ?? 0, $answer->wrote ?? 0);
        }

        return $draft ?? Draft::ofKind($kind);
    }

    private function read(Written $answer, Kind $kind): ?Draft
    {
        $line = fn (string $text, int $most) => Tidy::withoutClaims(Str::squish(Tidy::text($text, $most)));
        $headline = rtrim($line($answer->text('headline'), 80), '।. ');
        $categories = [];
        foreach (array_filter((array) ($answer->fields['categories'] ?? []), is_string(...)) as $category) {
            $category = rtrim($line($category, 40), '।. ');
            if (mb_strlen($category) > 1 && count($categories) < Kind::CATEGORIES) {
                $categories[mb_strtolower($category)] ??= $category;
            }
        }
        if ($headline === '' || $categories === []) {
            return null;
        }
        $look = $answer->text('look');

        return new Draft(in_array($look, ShopFront::LOOKS, true) ? $look : $kind->look(), $headline, $line($answer->text('intro'), 200), array_values($categories), true);
    }
}
