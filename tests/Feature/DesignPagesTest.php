<?php

namespace Tests\Feature;

use App\Modules\Catalogue\Models\Category;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Design\Design;
use App\Modules\Design\Drafts;
use App\Modules\Design\LiveDesign;
use App\Modules\Design\Models\Turn;
use App\Modules\Design\Models\Version;
use App\Modules\Shopfront\Preview;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Tenancy\Tenant;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** What a design looks like on the pages of a shop, and who may see a draft. */
final class DesignPagesTest extends TestCase
{
    private const AT = 'http://rongdhonu.poshora.test';

    private const PHOTO = ['path' => 'abcdefghijklmnopqrstuvwxyz012345', 'width' => 1200, 'height' => 900];

    private Shop $shop;

    private int $person;

    protected function setUp(): void
    {
        parent::setUp();
        $person = $this->person();
        $this->person = $person->id;
        $this->shop = $this->shop($person);
        $this->in(fn () => $this->shop->update(['status' => 'live']));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function in(callable $work, ?Shop $shop = null): mixed
    {
        app(Tenant::class)->actAs($this->person);

        return app(Tenant::class)->run($shop ?? $this->shop, $work);
    }

    /** @param array<string, mixed> $step */
    private function step(array $step, bool $photo = false): int
    {
        return $this->in(fn () => app(Drafts::class)->hand(Member::query()->where('user_id', $this->person)->firstOrFail(), $step, $photo ? self::PHOTO : null, Turn::withDraft()->id ?? 0)->id);
    }

    private function live(): void
    {
        $this->in(fn () => app(LiveDesign::class)->publish((int) Turn::withDraft()?->id, 'Sabrina'));
    }

    private function thing(string $name, ?int $category = null, int $pieces = 5): int
    {
        return $this->in(function () use ($name, $category, $pieces): int {
            $product = Product::query()->create(['name' => $name, 'status' => 'live', 'category_id' => $category]);
            $variant = Variant::query()->create(['product_id' => $product->id, 'price' => 50000, 'position' => 0]);
            $pieces > 0 && app(StockBook::class)->move($variant->id, Kind::Opening, $pieces);

            return $product->id;
        });
    }

    /** @return TestResponse<Response> */
    private function look(string $path): TestResponse
    {
        app(Tenant::class)->forget();

        return $this->get(str_starts_with($path, 'http') ? $path : self::AT.$path);
    }

    private function page(string $path): string
    {
        return (string) $this->look($path)->assertOk()->getContent();
    }

    public function test_sections_stand_in_their_order_around_the_goods(): void
    {
        $sari = $this->in(fn () => Category::query()->create(['name' => 'Sari', 'position' => 0])->id);
        $this->thing('Red sari', $sari);
        $gone = $this->thing('Sold sari', $sari, 0);
        $bag = $this->thing('Jute bag');
        // A tool is only made in the chat.
        foreach (array_diff(Design::KINDS, ['tool']) as $kind) {
            $this->step(['do' => 'section_add', 'kind' => $kind, 'title' => "Title of $kind", 'text' => "Words of $kind", 'which' => 'category', 'category' => $sari, 'groups' => [['name' => 'Group of list', 'lines' => [['name' => 'Line of list', 'text' => 'About it', 'price' => '1,250']]]], 'ask' => ['date']], $kind === 'picture');
        }
        $before = $this->page('/');
        $this->assertStringNotContainsString('Words of', $before);
        $this->live();

        foreach (['loom', 'orchard', 'reading'] as $look) {
            $this->step(['do' => 'look', 'look' => $look]);
            $this->live();
            $page = $this->page('/');
            $order = array_map(fn (string $words) => (int) strpos($page, $words), ['Words of notice', '<h1', 'Title of goods', 'Title of text', 'Words of text', 'Words of picture', 'Title of list', 'Group of list', 'Line of list', '1,250', 'Title of form', 'Words of form', 'name="day"', '<footer']);
            $sorted = $order;
            sort($sorted);
            $this->assertSame($sorted, $order, $look);
            $this->assertNotContains(0, $order, $look);
            $goods = Str::between($page, 'Title of goods', 'Title of text');
            $this->assertStringContainsString("/product/$gone", $goods);
            $this->assertLessThan(strpos($goods, 'Sold sari'), strpos($goods, 'Red sari'), 'what can be bought comes first');
            $this->assertStringNotContainsString("/product/$bag", $goods);
            $this->assertDoesNotMatchRegularExpression('/<[^>]+\s(style|on\w+)=/i', $page);
        }
    }

    public function test_goods_are_chosen_counted_and_never_empty_at_the_top(): void
    {
        $sari = $this->in(fn () => Category::query()->create(['name' => 'Sari', 'position' => 0])->id);
        $ids = array_map(fn (int $n) => $this->thing("Thing $n"), range(1, 12));
        $shown = function (): array {
            preg_match_all('#href="/product/(\d+)"#', $this->page('/'), $found);

            return array_map(intval(...), $found[1]);
        };
        $this->assertSame(array_slice(array_reverse($ids), 0, 9), $shown());

        // A category with nothing in it: the newest stand there instead.
        $this->step(['do' => 'section_change', 'section' => 'main', 'which' => 'category', 'category' => $sari, 'many' => 4]);
        $this->live();
        $this->assertSame(array_slice(array_reverse($ids), 0, 4), $shown());

        // Chosen ones keep the order of the seller. One that is no longer sold is left out.
        $this->step(['do' => 'section_change', 'section' => 'main', 'which' => 'chosen', 'products' => [$ids[2], $ids[7], $ids[0]]]);
        $this->live();
        $this->assertSame([$ids[2], $ids[7], $ids[0]], $shown());
        $this->in(fn () => Product::query()->whereKey($ids[7])->update(['status' => 'draft']));
        $this->assertSame([$ids[2], $ids[0]], $shown());

        // A row whose products are all gone is not there at all.
        $this->step(['do' => 'section_add', 'kind' => 'goods', 'title' => 'Only this', 'which' => 'chosen', 'products' => [$ids[5]]]);
        $this->live();
        $this->assertStringContainsString('Only this', $this->page('/'));
        $this->in(fn () => Product::query()->whereKey($ids[5])->update(['status' => 'draft']));
        $this->assertStringNotContainsString('Only this', $this->page('/'));
    }

    public function test_more_sections_do_not_mean_more_questions_to_the_database(): void
    {
        $sari = $this->in(fn () => Category::query()->create(['name' => 'Sari', 'position' => 0])->id);
        $ids = array_map(fn (int $n) => $this->thing("Thing $n", $n % 2 ? $sari : null), range(1, 12));
        $asked = 0;
        app('db')->listen(function () use (&$asked): void {
            $asked++;
        });
        $this->page('/');
        $asked = 0;
        $this->page('/');
        $plain = $asked;
        foreach (range(1, 11) as $n) {
            $this->step(['do' => 'section_add', 'kind' => 'goods', 'title' => "Row $n"] + [['which' => 'newest'], ['which' => 'category', 'category' => $sari], ['which' => 'chosen', 'products' => [$ids[$n]]]][$n % 3]);
        }
        $this->live();
        $asked = 0;
        $this->page('/');
        $this->assertLessThanOrEqual($plain, $asked);
    }

    public function test_the_colour_is_the_only_style_that_is_let_through(): void
    {
        $this->thing('Red sari');
        $this->assertStringNotContainsString('<style>', $this->page('/'));
        $this->step(['do' => 'colour', 'colour' => '#ffd400']);
        $this->live();
        foreach (['/', '/products', '/basket'] as $path) {
            $answer = $this->look($path)->assertOk();
            $style = Str::between((string) $answer->getContent(), '<style>', '</style>');
            $this->assertMatchesRegularExpression('/^:root\[data-look\]\{--color-brand:#[0-9a-f]{6};--color-on-brand:#fdfefd;--color-tint:#[0-9a-f]{6}\}$/', $style);
            $this->assertStringNotContainsString('#ffd400', $style, 'yellow cannot be read on white');
            $rules = (string) $answer->headers->get('Content-Security-Policy');
            $this->assertStringContainsString("style-src 'self' 'sha256-".base64_encode(hash('sha256', $style, true))."';", $rules);
            $this->assertStringNotContainsString('unsafe', $rules);
        }
    }

    public function test_own_pages_are_found_linked_and_plain_text(): void
    {
        $bad = '<script>alert(1)</script>"\' {{ 7*7 }}';
        $this->step(['do' => 'page_add', 'title' => 'About us', 'text' => "We weave.\n\n$bad"]);
        $this->step(['do' => 'page_add', 'title' => 'Hidden one', 'text' => 'Only for those with the link', 'foot' => false]);
        $this->look('/page/about-us')->assertNotFound();
        $this->live();

        $page = $this->page('/page/about-us');
        $this->assertStringContainsString('We weave.', $page);
        $this->assertStringNotContainsString('<script>alert', $page);
        $this->assertStringContainsString('{{ 7*7 }}', $page);
        $this->assertStringContainsString('<link rel="canonical" href="'.self::AT.'/page/about-us">', $page);
        $first = $this->page('/');
        $this->assertStringContainsString('href="/page/about-us"', $first);
        $this->assertStringNotContainsString('hidden-one', $first);
        $this->page('/page/hidden-one');
        $this->look('/sitemap.xml')->assertSee(self::AT.'/page/about-us');
        $this->look('/page/nothing-here')->assertNotFound();

        // Another shop has its own pages only.
        $other = $this->shop($this->person('+8801712000002', 'Karim'), 'karim-store');
        app(Tenant::class)->run($other, fn () => $other->update(['status' => 'live']));
        $this->look('http://karim-store.poshora.test/page/about-us')->assertNotFound();
    }

    public function test_a_draft_is_seen_in_the_frame_of_the_admin_and_nowhere_else(): void
    {
        $this->in(fn () => $this->shop->update(['status' => 'draft']));
        $this->thing('Red sari');
        $this->step(['do' => 'words', 'headline' => 'Not yet live']);
        $turn = $this->step(['do' => 'page_add', 'title' => 'About us', 'text' => 'We weave.']);
        $frame = $this->in(fn () => Preview::frame($this->shop, "draft-$turn"));

        $answer = $this->look($frame)->assertOk()->assertSee('Not yet live')->assertSee(' inert ', false)->assertSee('noindex', false)->assertDontSee('<script', false)
            ->assertDontSee('/preview/end', false)->assertHeaderMissing('X-Frame-Options');
        $this->assertStringContainsString('frame-ancestors http://'.parse_url((string) config('app.url'), PHP_URL_HOST).';', $answer->headers->get('Content-Security-Policy').';');
        $this->assertSame([], $answer->headers->getCookies());
        $this->look("$frame/about-us")->assertOk()->assertSee('We weave.');
        $this->look("$frame/other")->assertNotFound();
        $this->look('/')->assertDontSee('Not yet live')->assertHeader('X-Frame-Options', 'DENY');

        // The same draft in a tab of its own.
        $pass = Str::after($this->in(fn () => Preview::link($this->shop, "draft-$turn")), 'pass=');
        $this->withUnencryptedCookie('preview', $pass)->look('/')->assertOk()->assertSee('Not yet live')->assertSee('/preview/end', false)->assertHeader('X-Frame-Options', 'DENY');
        $this->withUnencryptedCookie('preview', $pass)->look('/page/about-us')->assertOk();
        $this->withUnencryptedCookie('preview', '');

        // A pass for the frame is no pass for a visit, and the other way round.
        $framePass = Str::after($frame, '/draft/');
        $this->look("/draft/$pass")->assertNotFound();
        $this->look("/preview?pass=$framePass")->assertNotFound();

        $this->travel(11)->minutes();
        $this->look($frame)->assertNotFound();
    }

    public function test_a_pass_for_a_draft_cannot_be_bent(): void
    {
        $mine = $this->step(['do' => 'words', 'headline' => 'Mine']);
        $next = $this->step(['do' => 'words', 'headline' => 'Next']);
        $other = $this->shop($this->person('+8801712000002', 'Karim'), 'karim-store');
        $pass = Str::after($this->in(fn () => Preview::frame($this->shop, "draft-$mine")), '/draft/');
        [, $until, $sign] = explode('.', $pass);

        foreach (["draft-$next.$until.$sign", 'draft-'.$mine.'.'.((int) $until + 60).".$sign", "live.$until.$sign", "draft-$mine.$until.", "draft-$mine", 'x'] as $wrong) {
            $this->look("/draft/$wrong")->assertNotFound();
        }
        $this->look("http://karim-store.poshora.test/draft/$pass")->assertNotFound();
        // Even a real pass of the other shop shows nothing of this one.
        $theirs = Preview::frame($other, "draft-$mine");
        $this->look($theirs)->assertNotFound();
        $this->look(Preview::frame($other, 'version-1'))->assertNotFound();
        $this->look(Preview::frame($other, 'live'))->assertOk();
    }

    public function test_an_older_design_can_be_looked_at(): void
    {
        $this->step(['do' => 'words', 'headline' => 'The first words']);
        $this->live();
        $this->step(['do' => 'words', 'headline' => 'The second words']);
        $this->live();
        $old = $this->in(fn () => Version::query()->orderByDesc('id')->skip(1)->value('id'));
        $this->look($this->in(fn () => Preview::frame($this->shop, "version-$old")))->assertOk()->assertSee('The first words')->assertDontSee('The second words');
        $this->look('/')->assertSee('The second words');
    }
}
