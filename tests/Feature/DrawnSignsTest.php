<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Catalogue\PhotoStore;
use App\Modules\Design\Credits;
use App\Modules\Design\Models\Turn;
use App\Modules\Design\Wishes;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shopfront\Models\ShopPicture;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Modules\Signs\Drawn;
use App\Modules\Signs\DrawSigns;
use App\Modules\Signs\NoSigns;
use App\Modules\Signs\PracticeSigns;
use App\Modules\Signs\RealSigns;
use App\Modules\Signs\SignMaker;
use App\Modules\Signs\Sketches;
use App\Modules\Signs\Trim;
use App\Modules\Writing\DayBook;
use App\Modules\Writing\Models\Writing;
use App\Support\Tenancy\Tenant;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Page;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Four signs drawn for credits: paid once, paid back when nothing came, and never another shop's. */
final class DrawnSignsTest extends TestCase
{
    private User $owner;

    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('photos');
        Queue::fake([DrawSigns::class]);
        // With the 10 taka that a first shop gets to try it: 300.
        config(['poshora.signs.driver' => 'practice', 'poshora.design.start' => 290]);
        $this->owner = $this->person();
        $this->shop = $this->shop($this->owner);
        $this->actingAs($this->owner);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function in(callable $work, ?Shop $shop = null): mixed
    {
        app(Tenant::class)->actAs($this->owner->id);

        return app(Tenant::class)->run($shop ?? $this->shop, $work);
    }

    private function ask(string $about = 'তাঁতের গামছা', string $colour = '#25357f'): void
    {
        $this->post('/s/rongdhonu/settings/shop/logo/draw', ['about' => $about, 'colour' => $colour])->assertRedirect()->assertSessionHasNoErrors();
    }

    private function work(): void
    {
        $job = Queue::pushed(DrawSigns::class)->last();
        $this->assertInstanceOf(DrawSigns::class, $job);
        app(Tenant::class)->forget();
        app()->call([$job, 'handle']);
    }

    private function left(): int
    {
        return $this->in(fn () => app(Credits::class)->balance());
    }

    private function last(): Turn
    {
        return $this->in(fn () => Turn::query()->where('way', 'logo')->orderByDesc('id')->firstOrFail());
    }

    /** @return list<int> */
    private function pictures(): array
    {
        return $this->in(fn () => array_values(ShopPicture::query()->orderBy('id')->pluck('id')->map(fn (mixed $id): int => is_numeric($id) ? (int) $id : 0)->all()));
    }

    /** @param Closure(): Drawn $draws */
    private function maker(Closure $draws): void
    {
        $this->app->instance(SignMaker::class, new class($draws) implements SignMaker
        {
            /** @param Closure(): Drawn $draws */
            public function __construct(private readonly Closure $draws) {}

            public function isThere(): bool
            {
                return true;
            }

            public function draw(string $about, string $colour): Drawn
            {
                return ($this->draws)();
            }

            public function scenes(string $about): Drawn
            {
                return ($this->draws)();
            }
        });
    }

    public function test_four_signs_cost_five_credits_and_one_becomes_the_logo_with_the_name_beside_it(): void
    {
        $this->get('/s/rongdhonu/settings/shop')->assertInertia(fn (Page $page) => $page->where('drawn.credits', 5)->where('drawn.left', 300)->where('drawn.state', null)->where('drawn.pictures', []));

        $this->ask();
        $this->assertSame(295, $this->left());
        $this->get('/s/rongdhonu/settings/shop')->assertInertia(fn (Page $page) => $page->where('drawn.state', 'waiting')->where('drawn.about', 'তাঁতের গামছা'));

        $this->work();
        $this->assertSame(295, $this->left());
        $this->assertSame(['done', 5], [$this->last()->state, $this->last()->used]);
        $this->get('/s/rongdhonu/settings/shop')->assertInertia(fn (Page $page) => $page->where('drawn.state', 'done')->where('drawn.why', null)->has('drawn.pictures', 4));

        [$first, $second] = $this->pictures();
        $this->in(fn () => ShopFront::query()->firstOrFail()->update(['logo_alone' => true]));
        $this->post('/s/rongdhonu/settings/shop/logo', ['picture' => $second, 'alone' => true])->assertRedirect()->assertSessionHasNoErrors();
        $front = $this->in(fn () => ShopFront::query()->firstOrFail());
        $this->assertSame($this->in(fn () => ShopPicture::query()->findOrFail($second)->path), $front->logo);
        $this->assertFalse($front->logo_alone);

        // The others stay with the pictures of the shop, and can go from there.
        $this->delete("/s/rongdhonu/pictures/$first")->assertRedirect()->assertSessionHasNoErrors();
        $this->assertCount(3, $this->pictures());
        $this->delete("/s/rongdhonu/pictures/$second")->assertSessionHasErrors('picture');
        $this->get('/s/rongdhonu/settings/shop')->assertInertia(fn (Page $page) => $page->has('drawn.pictures', 3));
    }

    public function test_the_signs_are_cut_to_what_is_on_them(): void
    {
        $this->ask();
        $this->work();

        $sizes = $this->in(fn () => ShopPicture::query()->orderBy('id')->get(['width', 'height'])->map(fn (ShopPicture $one) => [$one->width, $one->height])->all());
        // Bars of 524 by 460 on a sheet of 1024.
        $this->assertEqualsWithDelta(524, $sizes[1][0], 40);
        $this->assertEqualsWithDelta(460, $sizes[1][1], 40);
        $path = $this->in(fn () => ShopPicture::query()->orderBy('id')->firstOrFail()->path);
        $this->assertNotSame('', PhotoStore::url($path, 480));
    }

    #[DataProvider('faults')]
    public function test_when_nothing_is_drawn_nothing_is_paid(string $about, string $line): void
    {
        $this->ask($about);
        $this->work();

        $this->assertSame(300, $this->left());
        $this->assertSame(['failed', 0], [$this->last()->state, $this->last()->used]);
        $this->assertSame([], $this->pictures());
        $this->get('/s/rongdhonu/settings/shop')->assertInertia(fn (Page $page) => $page->where('drawn.state', 'failed')->where('drawn.why', __("seller.$line")));
    }

    /** @return array<string, array{string, string}> */
    public static function faults(): array
    {
        return ['away' => ['practice away', 'sign_away'], 'busy' => ['practice busy', 'sign_busy_there'], 'refused' => ['practice refused', 'sign_refused']];
    }

    public function test_signs_that_were_paid_stay_to_choose_from_after_another_try(): void
    {
        $this->ask();
        $this->work();
        $first = $this->in(fn () => Sketches::offered());
        $this->assertCount(4, $first);
        $this->ask('practice refused');
        $this->assertSame($first, $this->in(fn () => Sketches::offered()));
        $this->work();
        $this->get('/s/rongdhonu/settings/shop')->assertInertia(fn (Page $page) => $page->where('drawn.state', 'failed')->has('drawn.pictures', 4));
        $this->ask();
        $this->work();
        $this->assertCount(8, $this->in(fn () => Sketches::offered()));
        $this->post('/s/rongdhonu/settings/shop/logo', ['picture' => $first[0], 'alone' => false])->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_signs_go_again_when_they_could_not_be_written_down(): void
    {
        $this->ask();
        Turn::updating(fn (Turn $turn) => $turn->state !== 'done' || throw new RuntimeException('The process is gone.'));
        try {
            $this->work();
            $this->fail('The fault was hidden.');
        } catch (RuntimeException $e) {
            $this->assertSame('The process is gone.', $e->getMessage());
        } finally {
            Turn::flushEventListeners();
        }
        $this->assertSame([0, 300], [$this->in(fn () => ShopPicture::query()->count()), $this->in(fn () => app(Credits::class)->balance())]);
    }

    public function test_for_two_signs_only_a_part_is_paid(): void
    {
        $this->ask('practice two');
        $this->work();

        $this->assertCount(2, $this->pictures());
        $this->assertSame(2, $this->last()->used);
        $this->assertSame(298, $this->left());
    }

    public function test_files_that_are_no_signs_are_not_kept(): void
    {
        $this->maker(fn () => new Drawn(['', 'text', '<svg xmlns="http://www.w3.org/2000/svg"/>', self::sheet(300, 300)]));
        $this->ask();
        $this->work();

        $this->assertSame([], $this->pictures());
        $this->assertSame(300, $this->left());
        $this->assertNull(Trim::around(self::sheet(3000, 100)));
        $this->assertNull(Trim::around(self::sheet(20, 20)));
    }

    /** @return string a picture with nothing on it */
    private static function sheet(int $width, int $height): string
    {
        $picture = imagecreatetruecolor(max(1, $width), max(1, $height));
        imagesavealpha($picture, true);
        imagealphablending($picture, false);
        imagefill($picture, 0, 0, (int) imagecolorallocatealpha($picture, 0, 0, 0, 127));
        ob_start();
        imagepng($picture);

        return (string) ob_get_clean();
    }

    public function test_a_sign_on_a_full_sheet_is_kept_whole(): void
    {
        $picture = imagecreatetruecolor(400, 300);
        imagefilledrectangle($picture, 0, 0, 399, 299, (int) imagecolorallocate($picture, 20, 90, 60));
        ob_start();
        imagepng($picture);
        $size = getimagesizefromstring((string) Trim::around((string) ob_get_clean()));

        $this->assertNotFalse($size);
        $this->assertSame([400, 300], [$size[0], $size[1]]);
    }

    public function test_a_second_press_while_one_is_drawn_costs_nothing(): void
    {
        $this->ask();
        $this->post('/s/rongdhonu/settings/shop/logo/draw', ['about' => 'শাড়ি', 'colour' => '#25357f'])->assertSessionHasErrors(['about' => __('seller.sign_busy')]);

        $this->assertSame(295, $this->left());
        Queue::assertPushedTimes(DrawSigns::class, 1);
    }

    public function test_the_same_job_twice_draws_and_pays_once(): void
    {
        $this->ask();
        $this->work();
        $this->work();

        $this->assertCount(4, $this->pictures());
        $this->assertSame(295, $this->left());
    }

    public function test_without_enough_credits_nothing_begins(): void
    {
        config(['poshora.design.start' => 4]);
        $own = $this->left() - 4;
        config(['poshora.signs.credits' => $own + 5]);

        $this->post('/s/rongdhonu/settings/shop/logo/draw', ['about' => 'শাড়ি', 'colour' => '#25357f'])->assertSessionHasErrors('about');
        $this->assertSame($own + 4, $this->left());
        $this->assertFalse($this->in(fn () => Turn::query()->exists()));
        Queue::assertNothingPushed();
    }

    public function test_the_shops_own_money_pays_when_the_free_ones_are_over_and_comes_back(): void
    {
        config(['poshora.design.start' => 2]);
        $before = $this->left();
        $this->assertGreaterThanOrEqual(5, $before);
        $this->ask('practice away');
        $this->assertSame($before - 5, $this->left());

        $this->work();
        $this->assertSame($before, $this->left());
    }

    public function test_a_fault_in_our_own_code_pays_back_too(): void
    {
        $this->maker(fn () => throw new RuntimeException('odd'));
        $this->ask();
        try {
            $this->work();
            $this->fail('The fault was hidden.');
        } catch (RuntimeException $e) {
            $this->assertSame('odd', $e->getMessage());
        }

        $this->assertSame(300, $this->left());
        $this->get('/s/rongdhonu/settings/shop')->assertInertia(fn (Page $page) => $page->where('drawn.why', __('seller.sign_odd')));
    }

    public function test_a_worker_that_died_pays_back_and_its_late_signs_are_thrown_away(): void
    {
        $this->maker(function (): Drawn {
            // The clock gives it up while it is still drawing.
            $this->in(fn () => app(Credits::class)->settle(Turn::query()->sole()->id, 0));
            Turn::query()->sole()->update(['state' => 'failed', 'ended_at' => now(), 'answer' => [['say' => 'failed.away']]]);

            return (new PracticeSigns)->draw('x', '#25357f');
        });
        $this->ask();
        $this->work();

        $this->assertSame([], $this->pictures());
        $this->assertSame([], Storage::disk('photos')->allFiles());
        $this->assertSame(300, $this->left());

        $this->app->forgetInstance(SignMaker::class);
        $this->ask();
        $job = Queue::pushed(DrawSigns::class)->last();
        $this->assertInstanceOf(DrawSigns::class, $job);
        $job->failed(new RuntimeException('killed'));
        $this->assertSame(300, $this->left());
    }

    public function test_a_stop_is_free_only_before_the_drawing_has_begun(): void
    {
        $this->ask();
        $this->in(fn () => $this->assertTrue(app(Wishes::class)->stop($this->last()->id)));
        $this->assertSame(300, $this->left());

        $this->maker(function (): Drawn {
            $this->in(fn () => $this->assertTrue(app(Wishes::class)->stop(Turn::query()->where('way', 'logo')->orderByDesc('id')->firstOrFail()->id)));

            return (new PracticeSigns)->draw('x', '#25357f');
        });
        $this->ask();
        $this->work();
        $this->assertSame([5, 295, []], [$this->last()->used, $this->left(), $this->pictures()]);
    }

    public function test_it_ends_after_many_times_in_a_day(): void
    {
        $this->in(function (): void {
            foreach (range(1, 15) as $ignored) {
                $entry = app(DayBook::class)->begin('logo', $this->owner->id);
                app(DayBook::class)->end($entry, false, 0, 0);
            }
        });

        $this->post('/s/rongdhonu/settings/shop/logo/draw', ['about' => 'শাড়ি', 'colour' => '#25357f'])->assertSessionHasErrors(['about' => __('seller.sign_enough')]);
        $this->assertSame(300, $this->left());
    }

    public function test_only_who_may_change_the_looks_and_the_settings_can_ask(): void
    {
        foreach ([Role::OrderStaff, Role::Packer, Role::Accounts] as $i => $role) {
            $other = $this->person("+88017120000{$i}9");
            $this->seat($this->shop, $other, $role);
            $this->actingAs($other)->post('/s/rongdhonu/settings/shop/logo/draw', ['about' => 'শাড়ি', 'colour' => '#25357f'])->assertForbidden();
        }
        $this->assertSame(300, $this->left());
        Queue::assertNothingPushed();
    }

    public function test_who_lost_the_right_meanwhile_gets_nothing_drawn(): void
    {
        $manager = $this->person('+8801712000077');
        $seat = $this->seat($this->shop, $manager, Role::Manager);
        $this->actingAs($manager);
        $this->ask();
        $this->in(fn () => $seat->update(['role' => Role::Packer]));
        $this->work();

        $this->assertSame([], $this->pictures());
        $this->assertSame(300, $this->left());
        $this->assertSame('failed.no_right', $this->last()->answer[0]['say']);
    }

    public function test_another_shops_sign_and_an_ordinary_picture_are_refused(): void
    {
        $this->ask();
        $this->work();
        $mine = $this->pictures()[0];

        $stranger = $this->person('+8801712000088');
        $this->shop($stranger, 'neel');
        $this->actingAs($stranger)->post('/s/neel/settings/shop/logo', ['picture' => $mine, 'alone' => false])->assertNotFound();

        $this->actingAs($this->owner);
        $plain = $this->in(fn () => ShopPicture::query()->create(['path' => str_repeat('z', 32), 'width' => 10, 'height' => 10])->id);
        $this->post('/s/rongdhonu/settings/shop/logo', ['picture' => $plain, 'alone' => false])->assertNotFound();
        $this->assertNull($this->in(fn () => ShopFront::query()->firstOrFail()->logo));
    }

    public function test_what_is_typed_is_checked(): void
    {
        foreach ([['', '#25357f', 'about'], [str_repeat('ক', 201), '#25357f', 'about'], ["\u{200B}\u{200B}", '#25357f', 'about'], ['শাড়ি', 'red', 'colour'], ['শাড়ি', '#25357g', 'colour']] as [$about, $colour, $wrong]) {
            $this->post('/s/rongdhonu/settings/shop/logo/draw', ['about' => $about, 'colour' => $colour])->assertSessionHasErrors($wrong);
        }
        $this->assertSame(300, $this->left());
    }

    public function test_when_it_is_off_the_page_does_not_offer_it(): void
    {
        config(['poshora.signs.driver' => 'off']);
        $this->assertInstanceOf(NoSigns::class, app(SignMaker::class));
        $this->get('/s/rongdhonu/settings/shop')->assertOk()->assertInertia(fn (Page $page) => $page->where('drawn', null));
        $this->post('/s/rongdhonu/settings/shop/logo/draw', ['about' => 'শাড়ি', 'colour' => '#25357f'])->assertSessionHasErrors(['about' => __('seller.sign_off')]);
        $this->assertSame(300, $this->left());

        // A company that was not looked into is as good as none.
        config(['poshora.signs.driver' => 'real', 'poshora.signs.company' => 'somebody', 'poshora.signs.model' => 'x']);
        $this->assertInstanceOf(NoSigns::class, app(SignMaker::class));
    }

    public function test_the_company_gets_what_is_sold_and_the_colour_but_not_the_name(): void
    {
        config(['ai.providers.openai.key' => 'secret-key-1234']);
        $this->app->instance(SignMaker::class, new RealSigns('openai', 'gpt-image-test'));
        $files = (new PracticeSigns)->draw('x', '#25357f')->files;
        Http::fake(['api.openai.com/*' => Http::response(['created' => 1, 'data' => array_map(fn (string $one) => ['b64_json' => base64_encode($one)], $files), 'usage' => ['input_tokens' => 90, 'output_tokens' => 4200]])]);
        $this->ask();
        $this->work();

        $this->assertCount(4, $this->pictures());
        $entry = $this->in(fn () => Writing::query()->where('kind', 'logo')->sole());
        $this->assertSame([90, 4200], [$entry->read, $entry->wrote]);
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            $order = is_string($request['prompt']) ? $request['prompt'] : '';
            $this->assertStringContainsString('তাঁতের গামছা', $order);
            $this->assertStringContainsString('#25357f', $order);
            $this->assertStringNotContainsStringIgnoringCase('rongdhonu', $order);
            $this->assertStringNotContainsString('Sabrina', $order);

            return $request['n'] === 4 && $request['background'] === 'transparent' && $request['moderation'] === 'auto' && $request['size'] === '1024x1024';
        });
    }

    #[DataProvider('answers')]
    public function test_what_the_company_says_becomes_a_line_for_the_seller(int $status, string $line): void
    {
        config(['ai.providers.openai.key' => 'secret-key-1234']);
        $this->app->instance(SignMaker::class, new RealSigns('openai', 'gpt-image-test'));
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'no', 'type' => 'x', 'code' => 'x']], $status)]);
        $this->ask();
        $this->work();

        $this->assertSame(300, $this->left());
        $this->get('/s/rongdhonu/settings/shop')->assertInertia(fn (Page $page) => $page->where('drawn.why', __("seller.$line")));
    }

    /** @return array<string, array{int, string}> */
    public static function answers(): array
    {
        return ['it will not draw this' => [400, 'sign_refused'], 'too many' => [429, 'sign_busy_there'], 'a wrong key' => [401, 'sign_away'], 'it is down' => [500, 'sign_away']];
    }

    public function test_two_backgrounds_for_an_ad_cost_the_same_and_are_kept_whole(): void
    {
        $this->post('/s/rongdhonu/pictures/ad/scene', ['about' => 'কাঠের টেবিল'])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(295, $this->left());
        $turn = $this->in(fn () => Turn::query()->sole());
        $this->assertSame(['ground', 'waiting'], [$turn->way, $turn->state]);
        $this->work();
        $this->get('/s/rongdhonu/pictures/ad')->assertInertia(fn (Page $page) => $page->where('scenes.state', 'done')->where('scenes.left', 295)->has('scenes.pictures', 2));
        // They are no logos, neither on that page nor by their number.
        $this->get('/s/rongdhonu/settings/shop')->assertInertia(fn (Page $page) => $page->where('drawn.pictures', [])->where('drawn.state', null));
        $this->post('/s/rongdhonu/settings/shop/logo', ['picture' => $this->pictures()[0], 'alone' => false])->assertNotFound();
        $one = $this->in(fn () => ShopPicture::query()->orderBy('id')->firstOrFail());
        $this->assertSame([1024, 1536], [$one->width, $one->height]);
        $this->assertNull($this->in(fn () => Turn::withDraft()));
        $this->assertSame(14, $this->in(fn () => app(DayBook::class)->logosLeft()));
    }

    public function test_a_background_that_fails_is_given_back_and_for_one_only_a_part_is_paid(): void
    {
        $this->post('/s/rongdhonu/pictures/ad/scene', ['about' => 'practice refused']);
        $this->work();
        $this->assertSame(300, $this->left());
        $this->get('/s/rongdhonu/pictures/ad')->assertInertia(fn (Page $page) => $page->where('scenes.why', __('seller.sign_refused')));
        Queue::fake([DrawSigns::class]);
        $this->post('/s/rongdhonu/pictures/ad/scene', ['about' => 'practice one']);
        $this->work();
        $this->assertSame(298, $this->left());
        $this->assertCount(1, $this->pictures());
    }

    public function test_the_company_gets_the_place_but_nothing_of_the_shop(): void
    {
        config(['ai.providers.openai.key' => 'secret-key-1234']);
        $this->app->instance(SignMaker::class, new RealSigns('openai', 'gpt-image-test'));
        $files = (new PracticeSigns)->scenes('x')->files;
        Http::fake(['api.openai.com/*' => Http::response(['created' => 1, 'data' => array_map(fn (string $one) => ['b64_json' => base64_encode($one)], $files), 'usage' => ['input_tokens' => 90, 'output_tokens' => 4200]])]);
        $this->post('/s/rongdhonu/pictures/ad/scene', ['about' => 'কাঠের টেবিল']);
        $this->work();
        $this->assertCount(2, $this->pictures());
        Http::assertSent(function (Request $request): bool {
            $order = is_string($request['prompt']) ? $request['prompt'] : '';
            $this->assertStringContainsString('কাঠের টেবিল', $order);
            $this->assertStringNotContainsStringIgnoringCase('rongdhonu', $order);

            return $request['n'] === 2 && $request['background'] === 'opaque' && $request['output_format'] === 'jpeg' && $request['moderation'] === 'auto' && $request['size'] === '1024x1536';
        });
    }

    public function test_a_drawn_logo_is_no_draft_of_the_shop_and_no_line_in_the_chat(): void
    {
        config(['poshora.writer.driver' => 'practice']);
        $this->ask();
        $this->work();

        $this->assertNull($this->in(fn () => Turn::withDraft()));
        $this->get('/s/rongdhonu/look')->assertInertia(fn (Page $page) => $page->where('chat.turns', [])->where('draft.changes', 0));
        $this->expectException(QueryException::class);
        $this->in(fn () => DB::transaction(fn () => Turn::query()->create(['user_id' => $this->owner->id, 'by_name' => 'x', 'way' => 'logo', 'said' => 'x', 'state' => 'done', 'ended_at' => now(), 'base' => 'x', 'draft' => []])));
    }
}
