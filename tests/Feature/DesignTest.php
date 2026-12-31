<?php

namespace Tests\Feature;

use App\Modules\Catalogue\Models\Category;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Design\Design;
use App\Modules\Design\DesignRefused;
use App\Modules\Design\Drafts;
use App\Modules\Design\LiveDesign;
use App\Modules\Design\Models\Turn;
use App\Modules\Design\Models\Version;
use App\Modules\Design\Steps;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The draft of a design, and how it goes live, before any page or chat is involved. */
final class DesignTest extends TestCase
{
    private const PHOTO = ['path' => 'abcdefghijklmnopqrstuvwxyz012345', 'width' => 1200, 'height' => 900];

    private Shop $shop;

    private Member $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $person = $this->person();
        $this->shop = $this->shop($person);
        app(Tenant::class)->actAs($person->id);
        app(Tenant::class)->enter($this->shop);
        $this->owner = Member::query()->where('user_id', $person->id)->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $step
     * @param  array{path: string, width: int, height: int}|null  $photo
     */
    private function hand(array $step, ?array $photo = null): Design
    {
        return Design::read((array) app(Drafts::class)->hand($this->owner, $step, $photo, Turn::withDraft()->id ?? 0)->fresh()?->draft);
    }

    private function live(): Design
    {
        return app(LiveDesign::class)->now();
    }

    /** @return list<string> */
    private function kinds(Design $design): array
    {
        return array_column($design->sections, 'kind');
    }

    /** @param callable(): mixed $work */
    private function refused(string $why, callable $work): void
    {
        try {
            $work();
        } catch (DesignRefused $e) {
            $this->assertSame($why, $e->reason);

            return;
        }
        $this->fail("Not refused: $why");
    }

    public function test_a_new_shop_has_a_design_and_no_draft(): void
    {
        $this->assertSame(['main'], $this->kinds($this->live()));
        $this->assertNull(Turn::withDraft());
        $this->assertSame($this->live()->sign(), app(Drafts::class)->now()->sign());
        $this->assertSame(Design::plain(), $this->live()->sections);
    }

    public function test_buyers_see_nothing_of_a_draft_until_it_goes_live(): void
    {
        $before = $this->live()->sign();
        $this->hand(['do' => 'colour', 'colour' => '#B01E4A']);
        $this->hand(['do' => 'words', 'headline' => '  Eid saris  ', 'intro' => 'Woven by hand']);
        $this->hand(['do' => 'section_add', 'kind' => 'notice', 'text' => 'Free delivery this week']);
        $this->hand(['do' => 'page_add', 'title' => 'About us', 'text' => "We weave.\r\n\r\nSince 1998."]);
        $this->assertSame($before, $this->live()->sign());

        $draft = app(Drafts::class)->now();
        app(LiveDesign::class)->publish((int) Turn::withDraft()?->id, 'Sabrina');
        $live = $this->live();
        $this->assertSame($draft->sign(), $live->sign());
        $this->assertSame(['#b01e4a', 'Eid saris', 'Woven by hand'], [$live->colour, $live->headline, $live->intro]);
        $this->assertSame(['notice', 'main'], $this->kinds($live), 'A notice stands above the rest');
        $this->assertSame([['address' => 'about-us', 'title' => 'About us', 'text' => "We weave.\n\nSince 1998.", 'foot' => true]], $live->pages);
        $this->assertNull(Turn::withDraft());
        $this->assertSame(0, Turn::open()->count());
        $this->assertSame([$before, $live->sign()], Version::query()->orderBy('id')->pluck('sign')->all());
    }

    public function test_what_came_from_elsewhere_between_two_versions_can_be_brought_back(): void
    {
        $live = function (string $headline): void {
            $this->hand(['do' => 'words', 'headline' => $headline]);
            app(LiveDesign::class)->publish((int) Turn::withDraft()?->id, 'Sabrina');
        };
        $live('First');
        ShopFront::mine()->update(['headline' => 'Arranged']);
        $live('Third');
        $live('Fourth');
        $this->assertSame(['', 'First', 'Arranged', 'Third', 'Fourth'], Version::query()->orderBy('id')->get()->map(fn (Version $one) => $one->design['headline'])->all());
    }

    public function test_undo_gives_the_exact_draft_before(): void
    {
        $signs = [app(Drafts::class)->now()->sign()];
        $signs[] = $this->hand(['do' => 'look', 'look' => 'orchard'])->sign();
        $signs[] = $this->hand(['do' => 'photo'], self::PHOTO)->sign();
        $signs[] = $this->hand(['do' => 'section_add', 'kind' => 'text', 'title' => 'Care', 'text' => 'Wash cold'])->sign();
        $this->assertCount(4, array_unique($signs));
        while (count($signs) > 1) {
            $this->assertSame(array_pop($signs), app(Drafts::class)->now()->sign());
            app(Drafts::class)->undo((int) Turn::withDraft()?->id);
        }
        $this->assertSame($signs[0], app(Drafts::class)->now()->sign());
        $this->refused('no_draft', fn () => app(Drafts::class)->undo(0));
    }

    public function test_an_older_design_comes_back_as_it_was_and_first_as_a_draft(): void
    {
        ShopFront::mine()->update(['headline' => 'First day']);
        $first = $this->live()->sign();
        $this->hand(['do' => 'words', 'headline' => 'Second']);
        $this->hand(['do' => 'page_add', 'title' => 'Size', 'text' => 'S to XL']);
        app(LiveDesign::class)->publish((int) Turn::withDraft()?->id, 'Sabrina');
        $second = $this->live()->sign();

        app(Drafts::class)->back($this->owner, Version::query()->orderBy('id')->firstOrFail(), 0);
        $this->assertSame($second, $this->live()->sign());
        app(LiveDesign::class)->publish((int) Turn::withDraft()?->id, 'Sabrina');
        $this->assertSame($first, $this->live()->sign());
        $this->assertSame([], $this->live()->pages);
        $this->assertSame(3, Version::query()->count());
    }

    public function test_nobody_goes_over_the_work_of_somebody_else(): void
    {
        $this->hand(['do' => 'look', 'look' => 'reading']);
        $seen = (int) Turn::withDraft()?->id;
        $this->hand(['do' => 'look', 'look' => 'orchard']);
        $this->refused('draft_moved', fn () => app(LiveDesign::class)->publish($seen, 'Sabrina'));
        $this->refused('draft_moved', fn () => app(Drafts::class)->undo($seen));
        $this->refused('draft_moved', fn () => app(Drafts::class)->hand($this->owner, ['do' => 'look', 'look' => 'loom'], null, $seen));

        // The live shop was changed on another way since the draft began.
        ShopFront::mine()->update(['headline' => 'Changed elsewhere']);
        $this->refused('live_moved', fn () => app(LiveDesign::class)->publish((int) Turn::withDraft()?->id, 'Sabrina'));
        app(LiveDesign::class)->drop(Turn::withDraft()->id ?? 0);
        $this->assertSame('Changed elsewhere', app(Drafts::class)->now()->headline);
        $this->refused('no_draft', fn () => app(LiveDesign::class)->publish(0, 'Sabrina'));
    }

    public function test_a_wish_that_is_worked_on_holds_everything_else(): void
    {
        $this->hand(['do' => 'look', 'look' => 'reading']);
        $seen = (int) Turn::withDraft()?->id;
        $wish = ['user_id' => $this->owner->user_id, 'by_name' => 'Sabrina', 'way' => 'chat', 'said' => 'red please', 'base' => str_repeat('a', 32)];
        Turn::query()->create($wish);
        $this->refused('busy', fn () => $this->hand(['do' => 'look', 'look' => 'loom']));
        $this->refused('busy', fn () => app(LiveDesign::class)->publish($seen, 'Sabrina'));
        $this->refused('busy', fn () => app(LiveDesign::class)->drop(Turn::withDraft()->id ?? 0));

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('turns_one_at_a_time');
        Turn::query()->create($wish);
    }

    public function test_sections_are_placed_changed_and_taken_out(): void
    {
        $this->hand(['do' => 'section_add', 'kind' => 'text', 'title' => 'A', 'text' => 'a']);
        $a = $this->hand(['do' => 'section_add', 'kind' => 'text', 'title' => 'B', 'text' => 'b'])->sections[1]['id'];
        $design = $this->hand(['do' => 'section_add', 'kind' => 'picture', 'text' => 'loom', 'before' => $a], self::PHOTO);
        $this->assertSame(['main', 'picture', 'text', 'text'], $this->kinds($design));

        $b = $design->sections[3]['id'];
        $this->assertSame([$b, 'main'], array_slice(array_column($this->hand(['do' => 'section_move', 'section' => $b, 'before' => 'main'])->sections, 'id'), 0, 2));
        $this->assertSame($b, array_column($this->hand(['do' => 'section_move', 'section' => $b, 'before' => 'end'])->sections, 'id')[3]);
        $this->assertSame($b, array_column($this->hand(['do' => 'section_move', 'section' => $b, 'before' => $b])->sections, 'id')[3]);

        $design = $this->hand(['do' => 'section_change', 'section' => $b, 'text' => "new\nlines"]);
        $this->assertSame(['B', "new\nlines"], [$design->sections[3]['title'] ?? null, $design->sections[3]['text'] ?? null]);
        $this->assertSame(['main', 'picture', 'text'], $this->kinds($this->hand(['do' => 'section_drop', 'section' => $a])));
        $this->refused('main', fn () => $this->hand(['do' => 'section_drop', 'section' => 'main']));
        $this->refused('no_section', fn () => $this->hand(['do' => 'section_drop', 'section' => 'nothere']));
    }

    public function test_goods_are_only_those_of_this_shop(): void
    {
        $category = Category::query()->create(['name' => 'Saris']);
        $mine = Product::query()->create(['name' => 'Blue sari', 'status' => 'live'])->id;
        $also = Product::query()->create(['name' => 'Red sari', 'status' => 'live'])->id;
        $other = $this->shop($this->person('+8801712000002'), 'other');
        [$theirs, $their] = app(Tenant::class)->run($other, fn () => [Product::query()->create(['name' => 'Not mine', 'status' => 'live'])->id, Category::query()->create(['name' => 'X'])->id]);

        $design = $this->hand(['do' => 'section_change', 'section' => 'main', 'which' => 'chosen', 'products' => [$also, $theirs, $mine, $also], 'many' => 4]);
        $this->assertSame(['which' => 'chosen', 'category' => null, 'products' => [$also, $mine], 'many' => 4], $design->sections[0]['goods'] ?? null);
        $this->refused('chosen', fn () => $this->hand(['do' => 'section_change', 'section' => 'main', 'which' => 'chosen', 'products' => [$theirs]]));
        $this->refused('category', fn () => $this->hand(['do' => 'section_add', 'kind' => 'goods', 'title' => 'X', 'which' => 'category', 'category' => $their]));
        $design = $this->hand(['do' => 'section_add', 'kind' => 'goods', 'title' => 'Saris', 'which' => 'category', 'category' => $category->id]);
        $this->assertSame(['which' => 'category', 'category' => $category->id, 'products' => [], 'many' => 6], $design->sections[1]['goods'] ?? null);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function wrongSteps(): array
    {
        return [
            'unknown' => [['do' => 'delete_orders'], 'step'],
            'nothing' => [[], 'step'],
            'look' => [['do' => 'look', 'look' => 'neon'], 'look'],
            'look as a list' => [['do' => 'look', 'look' => ['loom']], 'look'],
            'colour with more' => [['do' => 'colour', 'colour' => 'red;}body{display:none'], 'colour'],
            'colour by name' => [['do' => 'colour', 'colour' => 'red'], 'colour'],
            'long headline' => [['do' => 'words', 'headline' => 'a'.str_repeat('b', 80)], 'long_headline'],
            'photo without one' => [['do' => 'photo', 'photo' => self::PHOTO], 'no_photo'],
            'picture without one' => [['do' => 'section_add', 'kind' => 'picture', 'photo' => self::PHOTO, 'text' => 'x'], 'no_photo'],
            'second main' => [['do' => 'section_add', 'kind' => 'main'], 'kind'],
            'html' => [['do' => 'section_add', 'kind' => 'html', 'text' => '<b>'], 'kind'],
            'empty text' => [['do' => 'section_add', 'kind' => 'text', 'text' => "  \u{202E} "], 'empty_text'],
            'long text' => [['do' => 'section_add', 'kind' => 'text', 'text' => str_repeat('a', 601)], 'long_text'],
            'long notice' => [['do' => 'section_add', 'kind' => 'notice', 'text' => str_repeat('a', 121)], 'long_notice'],
            'too many goods' => [['do' => 'section_change', 'section' => 'main', 'many' => 13], 'many'],
            'one of the goods' => [['do' => 'section_change', 'section' => 'main', 'many' => 1], 'many'],
            'many as a word' => [['do' => 'section_change', 'section' => 'main', 'many' => '4'], 'many'],
            'page without words' => [['do' => 'page_add', 'title' => 'About'], 'empty_page'],
            'page that is not there' => [['do' => 'page_drop', 'page' => 'about'], 'no_page'],
            'before nobody' => [['do' => 'section_add', 'kind' => 'notice', 'text' => 'x', 'before' => '../etc'], 'no_section'],
        ];
    }

    /** @param array<string, mixed> $step */
    #[DataProvider('wrongSteps')]
    public function test_a_wrong_step_changes_nothing(array $step, string $why): void
    {
        $before = $this->live()->sign();
        $this->refused($why, fn () => $this->hand($step));
        $this->assertSame(0, Turn::query()->count());
        $this->assertSame($before, $this->live()->sign());
    }

    public function test_there_is_an_end_to_sections_and_pages(): void
    {
        $design = $this->live();
        $steps = app(Steps::class);
        for ($n = 1; $n < Design::SECTIONS; $n++) {
            $design = $steps->take($design, ['do' => 'section_add', 'kind' => 'notice', 'text' => "n$n"]);
        }
        $this->refused('many_sections', fn () => $steps->take($design, ['do' => 'section_add', 'kind' => 'notice', 'text' => 'one more']));
        for ($n = 0; $n < Design::PAGES; $n++) {
            $design = $steps->take($design, ['do' => 'page_add', 'title' => 'আমাদের কথা', 'text' => 'x']);
        }
        $this->assertSame(['amader-ktha', 'amader-ktha-2', 'amader-ktha-3'], array_slice(array_column($design->pages, 'address'), 0, 3));
        $this->refused('many_pages', fn () => $steps->take($design, ['do' => 'page_add', 'title' => 'y', 'text' => 'x']));
        $design = $steps->take($design, ['do' => 'page_change', 'page' => 'amader-ktha-2', 'title' => 'New name', 'foot' => false]);
        $this->assertSame(['address' => 'amader-ktha-2', 'title' => 'New name', 'text' => 'x', 'foot' => false], $design->pages[1]);
        $this->assertCount(9, $steps->take($design, ['do' => 'page_drop', 'page' => 'amader-ktha-2'])->pages);
    }

    public function test_what_was_live_cannot_be_written_over(): void
    {
        $this->hand(['do' => 'look', 'look' => 'reading']);
        app(LiveDesign::class)->publish((int) Turn::withDraft()?->id, 'Sabrina');
        foreach (['update design_versions set by_name = null', 'delete from design_versions', 'delete from design_turns', 'update design_turns set said = null', 'update shop_credits set balance = 5', 'update credit_moves set amount = 5'] as $sql) {
            try {
                DB::transaction(fn () => DB::statement($sql));
                $this->fail("Allowed: $sql");
            } catch (QueryException $e) {
                $this->assertSame('42501', $e->getCode(), $sql);
            }
        }
        $this->expectExceptionMessage('This turn is over');
        DB::statement('update design_turns set closed_at = null');
    }
}
