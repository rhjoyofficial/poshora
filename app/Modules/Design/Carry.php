<?php

namespace App\Modules\Design;

use App\Modules\AdMaking\Making;
use App\Modules\Catalogue\Models\Category;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Modules\Writing\Tidy;
use App\Support\Money;
use App\Support\Words;

/**
 * Does the steps that a writer made out of a sentence. They are wishes of a stranger: each one
 * is checked as if somebody had typed it into an address, and what does not fit is said and left out.
 *
 * @phpstan-import-type Photo from Design
 * @phpstan-import-type Line from Answers
 * @phpstan-import-type Card from Adds
 */
final class Carry
{
    /** More steps than this are not one wish. */
    public const STEPS = 12;

    /** Where a "no" sends the seller. */
    public const ELSEWHERE = ['orders', 'money', 'buyers', 'staff', 'address', 'settings', 'products', 'other'];

    /** The longest page that can be changed in the chat. The writer does not see more of it. */
    public const PAGE = 1500;

    private const TEXTS = ['headline', 'intro', 'title', 'text'];

    public function __construct(private readonly Steps $steps, private readonly Offers $offers, private readonly Answers $answers, private readonly Adds $adds, private readonly Tools $tools) {}

    /**
     * @param  array<mixed>  $steps
     * @param  Photo|null  $photo
     * @return array{design: Design, answer: list<Line>, offers: list<array<string, mixed>>, adds: list<array<string, mixed>>, ad: array{product_id: int, text: string|null, day_amount: int|null, days: int|null}|null, done: int}
     */
    public function out(Design $design, array $steps, Member $by, string $said, ?array $photo): array
    {
        $amounts = new Amounts($said);
        $lines = $offers = $adds = [];
        $ad = null;
        $done = 0;
        // Which lines each step about prices or stock brought.
        $asked = [];

        foreach (array_slice(array_values($steps), 0, self::STEPS) as $step) {
            // Null is how a writer says "nothing about this".
            $step = is_array($step) ? array_filter($step, fn (mixed $one) => $one !== null) : [];
            $do = is_string($step['do'] ?? null) ? $step['do'] : null;
            try {
                if ($do === 'ask') {
                    $lines = [...$lines, ...$this->answers->to($step['about'] ?? null, $step['when'] ?? null, $by)];
                } elseif ($do === 'cannot') {
                    $where = in_array($step['about'] ?? null, self::ELSEWHERE, true) ? $step['about'] : 'other';
                    $lines[] = ['say' => "cannot.$where"];
                } elseif ($do === 'ad' && ! Making::isOffered()) {
                    $lines[] = ['say' => 'cannot.other'];
                } elseif ($do === 'ad') {
                    $ad === null || throw new DesignRefused('ad_one');
                    [$step, $cut] = $this->texts($step, $said, $design);
                    $ad = Adverts::plan($step, $amounts, $said);
                    $lines[] = ['say' => 'ad'];
                    ($cut || ($ad['text'] === null && ($step['text'] ?? '') !== '')) && $lines[] = ['say' => 'left_out'];
                    $done++;
                } elseif ($do === 'offer') {
                    $by->may(Permission::Products) || throw new DesignRefused('no_right');
                    $new = $this->offers->plan($step, $amounts, $offers);
                    $offers = [...$offers, ...$new];
                    $asked[] = $new;
                } elseif ($do === 'product_add' || $do === 'category_add') {
                    $by->may(Permission::Products) || throw new DesignRefused('no_right');
                    [$step, $cut] = $this->texts($step, $said, $design);
                    $adds[] = $this->adds->plan($step, $amounts, $said, $adds);
                    $cut && $lines[] = ['say' => 'left_out'];
                } else {
                    [$step, $cut] = $this->texts($step, $said, $design);
                    if (isset($step['groups'])) {
                        [$step['groups'], $more] = $this->listed($step, $amounts, $said, $design);
                        $cut = $cut || $more;
                    }
                    $tool = $this->tool($design, $step, $said);
                    $after = $this->steps->take($design, $step, $photo, $tool?->sign());
                    if ($after->sign() === $design->sign()) {
                        throw new DesignRefused('same_already');
                    }
                    // Only now it has a place.
                    $tool === null || $this->tools->keep($tool);
                    $lines[] = $this->told((string) $do, $step, $design, $after);
                    $cut && $lines[] = ['say' => 'left_out'];
                    $design = $after;
                    $done++;
                }
            } catch (DesignRefused $e) {
                $lines[] = ['say' => 'no', 'with' => ['why' => $e->reason]];
            }
        }
        if ($asked !== []) {
            try {
                [$offers, $over] = $this->offers->sum($offers);
                $over === [] || $lines[] = ['say' => 'over', 'with' => ['names' => implode(', ', array_slice($over, 0, 5)).(count($over) > 5 ? ' +'.(count($over) - 5) : '')], 'needs' => Permission::Products->value];
                $lines[] = ['say' => 'offer', 'needs' => Permission::Products->value];
                // A step of which nothing is left was refused, and that costs nothing.
                $done += count(array_filter($asked, fn (array $new) => array_intersect_key($new, $offers) !== []));
            } catch (DesignRefused $e) {
                $offers = [];
                $lines[] = ['say' => 'no', 'with' => ['why' => $e->reason]];
            }
        }

        if ($adds !== []) {
            $goods = array_keys(array_filter($adds, fn (array $one) => $one['kind'] === 'product'));
            // One photo and three products: nobody knows whose it is.
            $whose = $photo !== null && count($goods) === 1 ? $goods[0] : null;
            $photo !== null && count($goods) > 1 && $lines[] = ['say' => 'add_photo'];
            $adds = array_map(fn (array $one, int $at) => $one + ['with_photo' => $at === $whose], $adds, array_keys($adds));
            $lines[] = ['say' => 'add', 'needs' => Permission::Products->value];
            $done += count($adds);
        }

        return [
            'design' => $design, 'offers' => array_values($offers), 'adds' => $adds, 'ad' => $ad, 'done' => $done,
            // The same "no" twice helps nobody.
            'answer' => $lines === [] ? [['say' => 'not_understood']] : array_values(array_column(array_map(fn (array $line) => [json_encode($line), $line], $lines), 1, 0)),
        ];
    }

    /**
     * The code of a tool, looked through.
     *
     * @param  array<string, mixed>  $step
     */
    private function tool(Design $design, array $step, string $said): ?ToolCode
    {
        $now = $step['do'] === 'section_change' ? array_find($design->sections, fn (array $one) => $one['id'] === ($step['section'] ?? null)) : null;
        $kind = $step['do'] === 'section_add' ? $step['kind'] ?? null : $now['kind'] ?? null;

        return $kind === 'tool' && array_intersect_key($step, ['html' => 1, 'css' => 1, 'script' => 1]) !== [] ? $this->tools->read($step, $said, $now['tool'] ?? null) : null;
    }

    /**
     * @param  array<string, mixed>  $step
     * @return array{array<string, mixed>, bool} the step with clean texts, and whether something was left out
     */
    private function texts(array $step, string $said, Design $design): array
    {
        $cut = false;
        if (($step['do'] ?? null) === 'page_change' && isset($step['text'])) {
            $page = array_find($design->pages, fn (array $one) => $one['address'] === ($step['page'] ?? null));
            if ($page !== null && mb_strlen($page['text']) > self::PAGE) {
                throw new DesignRefused('page_by_hand');
            }
        }
        if (! is_string($step['do'] ?? null)) {
            throw new DesignRefused('step');
        }
        foreach (self::TEXTS as $name) {
            if (! isset($step[$name])) {
                continue;
            }
            $raw = is_string($step[$name]) ? $step[$name] : throw new DesignRefused('step');
            $most = str_starts_with($step['do'], 'page_') && $name === 'text' ? Design::LONG['page'] : 1000;
            $text = Tidy::text($raw, $most, $said);
            $safe = Tidy::withoutClaims($text);
            if ($safe === '' && trim($raw) !== '') {
                throw new DesignRefused('unproved');
            }
            $cut = $cut || $safe !== trim($text) || self::letters($text) !== self::letters(Words::cut($raw, $most));
            $step[$name] = $safe;
        }

        return [$step, $cut];
    }

    /**
     * A list of dishes, courses or services. A price stands in it only if the seller typed it now, or if it stood there before:
     * at the same name, or under a name that is new, because names are put right and translated.
     *
     * @param  array<string, mixed>  $step
     * @return array{list<array{name: string, lines: list<array<string, string>>}>, bool}
     */
    private function listed(array $step, Amounts $amounts, string $said, Design $design): array
    {
        $before = [];
        foreach (array_find($design->sections, fn (array $one) => $one['id'] === ($step['section'] ?? null))['groups'] ?? [] as $group) {
            foreach ($group['lines'] as $line) {
                $line['price'] === null || $before[mb_strtolower($line['name'])][] = $line['price'];
            }
        }
        $all = array_merge([], ...array_values($before));
        $cut = false;
        $clean = function (mixed $raw, int $most) use ($said, &$cut): string {
            $raw = is_string($raw ?? '') ? (string) $raw : throw new DesignRefused('groups');
            $safe = Tidy::withoutClaims(Tidy::text($raw, $most, $said));
            if ($safe === '' && trim($raw) !== '') {
                throw new DesignRefused('unproved');
            }
            $cut = $cut || self::letters($safe) !== self::letters($raw);

            return $safe;
        };
        $rows = fn (mixed $of, int $most): array => is_array($of) && count($of) <= $most && array_filter($of, fn (mixed $one) => ! is_array($one)) === [] ? array_values($of) : throw new DesignRefused('groups');

        $groups = array_map(fn (array $group): array => [
            'name' => $clean($group['name'] ?? null, Design::LONG['group']),
            'lines' => array_map(function (array $line) use ($clean, $before, $all, $amounts): array {
                $name = $clean($line['name'] ?? null, Design::LONG['line']);
                $price = $line['price'] ?? null;
                if ($price !== null) {
                    $read = is_string($price) || is_int($price) ? Money::read($price) : null;
                    $price = $read !== null && in_array($read, $before[mb_strtolower($name)] ?? $all, true) ? $read : $amounts->take($price);
                }

                return ['name' => $name, 'text' => $clean($line['text'] ?? null, Design::LONG['about']), 'price' => $price === null ? '' : Money::plain($price)];
            }, $rows($group['lines'] ?? null, Design::LINES)),
        ], $rows($step['groups'], Design::GROUPS));

        return [$groups, $cut];
    }

    /** Only the letters: another space or line is not a word that went missing. */
    private static function letters(string $text): int
    {
        return (int) preg_match_all('/[\p{L}\p{N}]/u', Words::clean($text));
    }

    /**
     * @param  array<string, mixed>  $step
     * @return Line
     */
    private function told(string $do, array $step, Design $before, Design $after): array
    {
        $part = fn (Design $in, mixed $id): string => (string) (array_find($in->sections, fn (array $one) => $one['id'] === $id)['kind'] ?? 'text');
        $page = fn (Design $in): string => (string) (array_find($in->pages, fn (array $one) => $one['address'] === ($step['page'] ?? null))['title'] ?? '');

        return match ($do) {
            'section_add' => ['say' => $do, 'with' => ['kind' => (string) $step['kind']]],
            'section_change', 'section_move', 'section_drop' => ['say' => $do, 'with' => ['kind' => $part($before, $step['section'] ?? null)]],
            'page_add' => ['say' => $do, 'with' => ['title' => (string) (array_last($after->pages)['title'] ?? '')]],
            'page_change' => ['say' => $do, 'with' => ['title' => $page($after)]],
            'page_drop' => ['say' => $do, 'with' => ['title' => $page($before)]],
            'look' => ['say' => $do, 'with' => ['look' => $after->look]],
            default => ['say' => $do],
        };
    }

    /** @return list<array{id: int, name: string}> */
    public static function categories(): array
    {
        return array_values(Category::query()->orderBy('position')->orderBy('id')->limit(100)->get(['id', 'name'])->map(fn (Category $one) => ['id' => $one->id, 'name' => $one->name])->all());
    }
}
