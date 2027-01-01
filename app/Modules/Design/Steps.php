<?php

namespace App\Modules\Design;

use App\Support\Money;
use App\Support\Words;
use Illuminate\Support\Str;

/**
 * The only ways to change a design. A button and a sentence in the chat both end here,
 * so the chat can do nothing that a hand could not do.
 *
 * @phpstan-import-type Photo from Design
 * @phpstan-import-type Section from Design
 */
final class Steps
{
    public const ALL = [
        'look', 'colour', 'words', 'photo', 'photo_off',
        'section_add', 'section_change', 'section_move', 'section_drop',
        'page_add', 'page_change', 'page_drop',
    ];

    public function __construct(private readonly Goods $goods) {}

    /**
     * @param  array<string, mixed>  $step  what to do, and with what
     * @param  Photo|null  $photo  one that came along and is already in our own store. Never from the step itself.
     * @param  string|null  $tool  the sign of code that was looked through and kept. Never from the step itself.
     *
     * @throws DesignRefused
     */
    public function take(Design $design, array $step, ?array $photo = null, ?string $tool = null): Design
    {
        return match ($step['do'] ?? null) {
            'look' => $design->with(['look' => $step['look'] ?? null]),
            'colour' => $design->with(['colour' => $this->colour($step['colour'] ?? null)]),
            'words' => $design->with(array_map($this->words(...), array_intersect_key($step, ['headline' => 1, 'intro' => 1]))),
            'photo' => $design->with(['photo' => $photo ?? throw new DesignRefused('no_photo')]),
            'photo_off' => $design->with(['photo' => null]),
            'section_add' => $this->add($design, $step, $photo, $tool),
            'section_change' => $this->change($design, $step, $photo, $tool),
            'section_move' => $this->move($design, $step),
            'section_drop' => $this->drop($design, $step),
            'page_add' => $this->addPage($design, $step),
            'page_change' => $this->changePage($design, $step),
            'page_drop' => $this->dropPage($design, $step),
            default => throw new DesignRefused('step'),
        };
    }

    private function colour(mixed $colour): ?string
    {
        // Null takes the colour of the look again.
        return $colour === null ? null : (is_string($colour) ? strtolower($colour) : throw new DesignRefused('colour'));
    }

    private function words(mixed $text): string
    {
        return trim(Words::clean($this->said($text)));
    }

    private function lines(mixed $text): string
    {
        return trim(Words::clean($this->said($text), true));
    }

    /** Nothing empties a text. Something that is no text at all is a mistake and empties nothing. */
    private function said(mixed $text): string
    {
        return is_string($text ?? '') ? (string) $text : throw new DesignRefused('step');
    }

    /**
     * @param  array<string, mixed>  $step
     * @param  Photo|null  $photo
     */
    private function add(Design $design, array $step, ?array $photo, ?string $tool): Design
    {
        $kind = $step['kind'] ?? null;
        if (! is_string($kind) || ! in_array($kind, Design::KINDS, true)) {
            throw new DesignRefused('kind');
        }
        $new = $this->fill(['id' => Str::lower(Str::random(8)), 'kind' => $kind], $step, $photo, $tool);
        $sections = $design->sections;
        array_splice($sections, $this->place($design, $step, $kind === 'notice' ? 0 : count($sections)), 0, [$new]);

        return $design->with(['sections' => $sections]);
    }

    /**
     * @param  array<string, mixed>  $step
     * @param  Photo|null  $photo
     */
    private function change(Design $design, array $step, ?array $photo, ?string $tool): Design
    {
        $at = $this->at($design, $step);
        $sections = $design->sections;
        $sections[$at] = $this->fill($sections[$at], $step, $photo, $tool);

        return $design->with(['sections' => $sections]);
    }

    /** @param array<string, mixed> $step */
    private function move(Design $design, array $step): Design
    {
        $at = $this->at($design, $step);
        $sections = $design->sections;
        [$one] = array_splice($sections, $at, 1);
        $rest = $design->sections;
        $to = $this->place($design, $step, count($rest));
        array_splice($sections, $to > $at ? $to - 1 : $to, 0, [$one]);

        return $design->with(['sections' => $sections]);
    }

    /** @param array<string, mixed> $step */
    private function drop(Design $design, array $step): Design
    {
        $at = $this->at($design, $step);
        if ($design->sections[$at]['kind'] === Design::MAIN) {
            throw new DesignRefused('main');
        }
        $sections = $design->sections;
        array_splice($sections, $at, 1);

        return $design->with(['sections' => $sections]);
    }

    /**
     * Puts what was named into a section and leaves the rest as it is.
     *
     * @param  array<string, mixed>  $section
     * @param  array<string, mixed>  $step
     * @param  Photo|null  $photo
     * @return array<string, mixed>
     */
    private function fill(array $section, array $step, ?array $photo, ?string $tool): array
    {
        $kind = $section['kind'];
        if (in_array($kind, ['goods', 'text', 'tool', 'list', 'form', 'posts'], true) && array_key_exists('title', $step)) {
            $section['title'] = $this->words($step['title']);
        }
        if (in_array($kind, ['text', 'picture', 'notice', 'form'], true) && array_key_exists('text', $step)) {
            $section['text'] = in_array($kind, ['text', 'form'], true) ? $this->lines($step['text']) : $this->words($step['text']);
        }
        if ($kind === 'picture') {
            $section['photo'] = $photo ?? $section['photo'] ?? throw new DesignRefused('no_photo');
        }
        if ($kind === 'tool') {
            $section['tool'] = $tool ?? $section['tool'] ?? throw new DesignRefused('no_tool');
        }
        if ($kind === 'list' && array_key_exists('groups', $step)) {
            $section['groups'] = $this->groups($step['groups']);
        }
        if ($kind === 'form') {
            $section['ask'] = $step['ask'] ?? $section['ask'] ?? [];
        }
        if ($kind === Design::MAIN || $kind === 'goods') {
            $section['goods'] = $this->goodsOf(is_array($section['goods'] ?? null) ? $section['goods'] : ['which' => 'newest', 'category' => null, 'products' => [], 'many' => 6], $step);
        }

        return $section;
    }

    /**
     * A list as somebody typed it. What was left empty altogether is passed over.
     *
     * @return list<array{name: string, lines: list<array{name: string, text: string, price: int|null}>}>
     */
    private function groups(mixed $typed): array
    {
        $rows = fn (mixed $of): array => is_array($of) && array_filter($of, fn (mixed $one) => ! is_array($one)) === [] ? array_values($of) : throw new DesignRefused('groups');
        $groups = [];
        foreach ($rows($typed) as $group) {
            $lines = [];
            foreach ($rows($group['lines'] ?? null) as $line) {
                $price = $line['price'] ?? '';
                $price = $price === '' ? null : ((is_string($price) || is_int($price) ? Money::read($price) : null) ?? throw new DesignRefused('price'));
                $new = ['name' => $this->words($line['name'] ?? null), 'text' => $this->words($line['text'] ?? null), 'price' => $price];
                $new === ['name' => '', 'text' => '', 'price' => null] || $lines[] = $new;
            }
            $name = $this->words($group['name'] ?? null);
            $name === '' && $lines === [] || $groups[] = ['name' => $name, 'lines' => $lines];
        }

        return $groups;
    }

    /**
     * @param  array<array-key, mixed>  $goods
     * @param  array<string, mixed>  $step
     * @return array<array-key, mixed>
     */
    private function goodsOf(array $goods, array $step): array
    {
        if (isset($step['which'])) {
            $which = $step['which'];
            $goods = [
                'which' => $which,
                'category' => $which === 'category' ? $this->goods->category($step['category'] ?? null) : null,
                'products' => $which === 'chosen' ? $this->goods->products($step['products'] ?? null) : [],
                'many' => $goods['many'],
            ];
        }
        if (isset($step['many'])) {
            $goods['many'] = $step['many'];
        }

        return $goods;
    }

    /** @param array<string, mixed> $step */
    private function at(Design $design, array $step): int
    {
        foreach ($design->sections as $at => $section) {
            if ($section['id'] === ($step['section'] ?? null)) {
                return $at;
            }
        }

        throw new DesignRefused('no_section');
    }

    /**
     * Where it goes, said as the section it stands in front of. "end" is the last place.
     *
     * @param  array<string, mixed>  $step
     */
    private function place(Design $design, array $step, int $else): int
    {
        $before = $step['before'] ?? null;

        return match ($before) {
            null => $else,
            'end' => count($design->sections),
            default => $this->at($design, ['section' => $before]),
        };
    }

    /** @param array<string, mixed> $step */
    private function addPage(Design $design, array $step): Design
    {
        $title = $this->words($step['title'] ?? null);

        return $design->with(['pages' => [...$design->pages, [
            'address' => $this->freeAddress($design, is_string($step['address'] ?? null) ? $step['address'] : '', $title),
            'title' => $title, 'text' => $this->lines($step['text'] ?? null), 'foot' => ($step['foot'] ?? true) === true,
        ]]]);
    }

    /** @param array<string, mixed> $step */
    private function changePage(Design $design, array $step): Design
    {
        $one = $this->pageOf($design, $step);
        $new = $one;
        array_key_exists('title', $step) && $new['title'] = $this->words($step['title']);
        array_key_exists('text', $step) && $new['text'] = $this->lines($step['text']);
        array_key_exists('foot', $step) && $new['foot'] = $step['foot'] === true;

        return $design->with(['pages' => array_map(fn (array $page) => $page === $one ? $new : $page, $design->pages)]);
    }

    /** @param array<string, mixed> $step */
    private function dropPage(Design $design, array $step): Design
    {
        $one = $this->pageOf($design, $step);

        return $design->with(['pages' => array_values(array_filter($design->pages, fn (array $page) => $page !== $one))]);
    }

    /**
     * @param  array<string, mixed>  $step
     * @return array{address: string, title: string, text: string, foot: bool}
     */
    private function pageOf(Design $design, array $step): array
    {
        foreach ($design->pages as $page) {
            if ($page['address'] === ($step['page'] ?? null)) {
                return $page;
            }
        }

        throw new DesignRefused('no_page');
    }

    /** The address stays the same when the title changes, so links that were shared keep working. */
    private function freeAddress(Design $design, string $wanted, string $title): string
    {
        $base = trim(substr(Str::slug($wanted) ?: Str::slug($title), 0, Design::LONG['address'] - 3), '-') ?: 'page';
        $taken = array_column($design->pages, 'address');
        for ($address = $base, $n = 2; in_array($address, $taken, true); $n++) {
            $address = "$base-$n";
        }

        return $address;
    }
}
