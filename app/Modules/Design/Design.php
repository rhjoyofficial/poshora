<?php

namespace App\Modules\Design;

use App\Modules\Shopfront\Models\ShopFront;

/**
 * Everything a seller can decide about the looks of the shop. It cannot be made with
 * something in it that a shop page does not know, so whatever is kept can be shown.
 *
 * @phpstan-type Photo array{path: string, width: int, height: int}
 * @phpstan-type Shown array{which: 'newest'|'category'|'chosen', category: int|null, products: list<int>, many: int}
 * @phpstan-type Section array{id: string, kind: 'main', goods: Shown}|array{id: string, kind: 'goods', title: string, goods: Shown}|array{id: string, kind: 'text', title: string, text: string}|array{id: string, kind: 'picture', photo: Photo, text: string}|array{id: string, kind: 'notice', text: string}|array{id: string, kind: 'tool', title: string, tool: string}
 * @phpstan-type OwnPage array{address: string, title: string, text: string, foot: bool}
 */
final readonly class Design
{
    /** The first picture, the headline and the goods. Every shop has it once and cannot take it out. */
    public const MAIN = 'main';

    public const KINDS = ['goods', 'text', 'picture', 'notice', 'tool'];

    public const SECTIONS = 12;

    public const PAGES = 10;

    public const GOODS = [2, 12];

    public const CHOSEN = 12;

    /** The longest text of each kind. */
    public const LONG = ['headline' => 80, 'intro' => 200, 'title' => 80, 'text' => 600, 'picture' => 200, 'notice' => 120, 'page' => 5000, 'address' => 40];

    /**
     * @param  value-of<ShopFront::LOOKS>  $look
     * @param  Photo|null  $photo
     * @param  list<Section>  $sections
     * @param  list<OwnPage>  $pages
     */
    private function __construct(
        public string $look,
        public ?string $colour,
        public string $headline,
        public string $intro,
        public ?array $photo,
        public array $sections,
        public array $pages,
    ) {}

    /** @param array<string, mixed> $kept */
    public static function read(array $kept): self
    {
        $look = $kept['look'] ?? null;
        $colour = $kept['colour'] ?? null;
        self::must(is_string($look) && in_array($look, ShopFront::LOOKS, true), 'look');
        self::must($colour === null || Colour::isOne($colour), 'colour');

        $sections = array_map(self::section(...), self::rows($kept['sections'] ?? null, self::SECTIONS, 'sections'));
        $ids = array_column($sections, 'id');
        self::must(count(array_unique($ids)) === count($ids), 'sections');
        self::must(count(array_filter($sections, fn (array $section) => $section['kind'] === self::MAIN)) === 1, 'main');

        $pages = array_map(self::page(...), self::rows($kept['pages'] ?? null, self::PAGES, 'pages'));
        $addresses = array_column($pages, 'address');
        self::must(count(array_unique($addresses)) === count($addresses), 'address_twice');

        return new self(
            $look, $colour,
            self::line($kept['headline'] ?? null, 'headline'), self::line($kept['intro'] ?? null, 'intro'),
            ($kept['photo'] ?? null) === null ? null : self::photo($kept['photo']),
            $sections, $pages,
        );
    }

    /**
     * The same design with something else in it, checked again.
     *
     * @param  array<string, mixed>  $change
     */
    public function with(array $change): self
    {
        return self::read($change + $this->kept());
    }

    /** @return array{look: string, colour: string|null, headline: string, intro: string, photo: Photo|null, sections: list<Section>, pages: list<OwnPage>} */
    public function kept(): array
    {
        return [
            'look' => $this->look, 'colour' => $this->colour, 'headline' => $this->headline, 'intro' => $this->intro,
            'photo' => $this->photo, 'sections' => $this->sections, 'pages' => $this->pages,
        ];
    }

    /** Two designs with the same sign look the same. */
    /** @return list<string> every text that a buyer can read */
    public function texts(): array
    {
        $of = fn (array $all): array => array_merge(...array_map(fn (array $one) => [(string) ($one['title'] ?? ''), (string) ($one['text'] ?? '')], array_values($all)));

        return array_values(array_filter([$this->headline, $this->intro, ...$of($this->sections), ...$of($this->pages)], fn (string $one) => $one !== ''));
    }

    public function sign(): string
    {
        return substr(hash('sha256', json_encode($this->kept(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), 0, 32);
    }

    /** The goods of a shop that chose nothing. */
    public const NEWEST = ['which' => 'newest', 'category' => null, 'products' => [], 'many' => 9];

    /** @return list<Section> what a shop has before anybody changed anything */
    public static function plain(): array
    {
        return [['id' => self::MAIN, 'kind' => 'main', 'goods' => self::NEWEST]];
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return Section
     */
    private static function section(array $row): array
    {
        $id = $row['id'] ?? null;
        $kind = $row['kind'] ?? null;
        self::must(is_string($id) && preg_match('/^[a-z0-9]{1,12}$/D', $id) === 1, 'sections');
        self::must(($id === self::MAIN) === ($kind === self::MAIN), 'main');

        return match ($kind) {
            'main' => ['id' => $id, 'kind' => 'main', 'goods' => self::goods($row['goods'] ?? null)],
            'goods' => ['id' => $id, 'kind' => 'goods', 'title' => self::line($row['title'] ?? null, 'title'), 'goods' => self::goods($row['goods'] ?? null)],
            'text' => ['id' => $id, 'kind' => 'text', 'title' => self::line($row['title'] ?? null, 'title'), 'text' => self::filled($row['text'] ?? null, 'text')],
            'picture' => ['id' => $id, 'kind' => 'picture', 'photo' => self::photo($row['photo'] ?? null), 'text' => self::line($row['text'] ?? null, 'picture')],
            'notice' => ['id' => $id, 'kind' => 'notice', 'text' => self::filled($row['text'] ?? null, 'notice')],
            'tool' => ['id' => $id, 'kind' => 'tool', 'title' => self::filled($row['title'] ?? null, 'title'), 'tool' => self::tool($row['tool'] ?? null)],
            default => throw new DesignRefused('kind'),
        };
    }

    /** Only the sign. What it stands for is kept once and never changes. */
    private static function tool(mixed $sign): string
    {
        self::must(is_string($sign) && preg_match('/^[0-9a-f]{32}$/D', $sign) === 1, 'no_tool');

        return $sign;
    }

    /** @return Shown */
    private static function goods(mixed $goods): array
    {
        self::must(is_array($goods), 'goods');
        $which = $goods['which'] ?? null;
        $category = $goods['category'] ?? null;
        $products = $goods['products'] ?? [];
        $many = $goods['many'] ?? null;
        self::must(in_array($which, ['newest', 'category', 'chosen'], true), 'goods');
        self::must(is_int($many) && $many >= self::GOODS[0] && $many <= self::GOODS[1], 'many');
        self::must($which === 'category' ? is_int($category) && $category > 0 : $category === null, 'category');
        self::must(is_array($products) && array_is_list($products) && count($products) <= self::CHOSEN
            && array_filter($products, fn (mixed $id) => ! is_int($id) || $id < 1) === [] && ($which === 'chosen') === ($products !== []), 'chosen');

        return ['which' => $which, 'category' => $category, 'products' => array_values(array_unique($products)), 'many' => $many];
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return OwnPage
     */
    private static function page(array $row): array
    {
        $address = $row['address'] ?? null;
        self::must(is_string($address) && strlen($address) <= self::LONG['address'] && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/D', $address) === 1, 'address');

        return ['address' => $address, 'title' => self::filled($row['title'] ?? null, 'title'), 'text' => self::filled($row['text'] ?? null, 'page'), 'foot' => ($row['foot'] ?? true) === true];
    }

    /** @return Photo */
    private static function photo(mixed $photo): array
    {
        self::must(is_array($photo), 'photo');
        [$path, $width, $height] = [$photo['path'] ?? null, $photo['width'] ?? null, $photo['height'] ?? null];
        self::must(is_string($path) && preg_match('/^[a-z0-9]{32}$/D', $path) === 1 && is_int($width) && is_int($height) && min($width, $height) > 0 && max($width, $height) <= 1200, 'photo');

        return ['path' => $path, 'width' => $width, 'height' => $height];
    }

    private static function line(mixed $text, string $kind): string
    {
        self::must($text === null || is_string($text), $kind);
        $text = trim((string) $text);
        self::must(mb_strlen($text) <= self::LONG[$kind], "long_$kind");

        return $text;
    }

    private static function filled(mixed $text, string $kind): string
    {
        $text = self::line($text, $kind);
        self::must($text !== '', "empty_$kind");

        return $text;
    }

    /** @return list<array<array-key, mixed>> */
    private static function rows(mixed $rows, int $most, string $what): array
    {
        self::must(is_array($rows) && array_is_list($rows) && array_filter($rows, fn (mixed $row) => ! is_array($row)) === [], $what);
        self::must(count($rows) <= $most, "many_$what");

        return $rows;
    }

    /** @phpstan-assert true $good */
    private static function must(bool $good, string $reason): void
    {
        if (! $good) {
            throw new DesignRefused($reason);
        }
    }
}
