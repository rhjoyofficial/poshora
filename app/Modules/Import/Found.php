<?php

namespace App\Modules\Import;

use App\Support\Words;

/** A product as another place tells about it: cleaned and cut to our sizes, but nothing guessed. */
final readonly class Found
{
    public const MOST_PHOTOS = 8;

    public const MOST_KINDS = 100;

    /**
     * @param  string  $key  the same for the same product each time it is read
     * @param  list<Kind>  $kinds
     * @param  list<string>  $photos  addresses
     * @param  string|null  $money  the currency it was said in, null if it was not said, "?" if it is not clear
     */
    private function __construct(
        public string $key,
        public string $name,
        public string $description,
        public ?string $category,
        public ?string $option1Name,
        public ?string $option2Name,
        public array $kinds,
        public array $photos,
        public ?string $money,
        public bool $cut,
    ) {}

    /**
     * @param  list<Kind>  $kinds
     * @param  list<string>  $photos
     */
    public static function of(string $key, string $name, string $description, ?string $category, ?string $option1Name, ?string $option2Name, array $kinds, array $photos, ?string $money, bool $cut = false): self
    {
        $line = fn (?string $text, int $most): ?string => ($text = Words::fromHtml((string) $text, $most)) === '' ? null : $text;
        $clean = [];
        foreach (array_slice($kinds, 0, 2 * self::MOST_KINDS) as $kind) {
            $one = new Kind($line($kind->option1, 40) ?? '', $line($kind->option2, 40) ?? '', $line($kind->code, 40), $kind->price, $kind->offer, $kind->stock, $kind->pieces);
            // Two kinds with one name would be one size twice.
            $clean[mb_strtolower("$one->option1\n$one->option2")] ??= $one;
        }

        return new self(
            hash('sha256', $key), $line($name, 120) ?? '', Words::fromHtml($description, 5000, true), $line($category, 60),
            $line($option1Name, 30), $line($option2Name, 30), array_slice(array_values($clean), 0, self::MOST_KINDS),
            array_slice(array_values(array_unique($photos)), 0, self::MOST_PHOTOS), self::currency($money), $cut || count($clean) > self::MOST_KINDS || count($kinds) > 2 * self::MOST_KINDS,
        );
    }

    /** The words of a stranger for a currency: three letters, taka in any spelling, or not clear. */
    public static function currency(?string $said): ?string
    {
        $said = $said === null ? '' : mb_strtoupper(trim(substr($said, 0, 40), " .\n\r\t"), 'UTF-8');

        return match (true) {
            $said === '' => null,
            in_array($said, ['BDT', 'TK', 'TAKA', "\u{09F3}", 'টাকা'], true) => 'BDT',
            default => preg_match('/^[A-Z]{2,4}$/D', $said) === 1 ? $said : '?',
        };
    }

    /** @param  array<string|null>  $said  @return string|null one for all, "?" when they do not agree */
    public static function oneCurrency(array $said): ?string
    {
        $all = array_values(array_unique(array_filter(array_map(self::currency(...), $said))));

        return count($all) > 1 ? '?' : $all[0] ?? null;
    }
}
