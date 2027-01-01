<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Beginning\Kind;
use App\Modules\Catalogue\Models\Category;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Design\Design;
use App\Modules\Design\LiveDesign;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Modules\Writing\DayBook;
use App\Modules\Writing\Models\Writing;
use App\Modules\Writing\NoWriter;
use App\Modules\Writing\PracticeWriter;
use App\Modules\Writing\Writer;
use App\Modules\Writing\WriterFailed;
use App\Modules\Writing\Written;
use App\Support\Tenancy\Tenant;
use App\Support\Words;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Page;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class BeginTest extends TestCase
{
    private const AT = '/s/rongdhonu/begin';

    private User $owner;

    private Shop $mine;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->person();
        $this->mine = $this->shop($this->owner);
        $this->actingAs($this->owner);
        $this->app->instance(Writer::class, new PracticeWriter);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function inShop(callable $work): mixed
    {
        return app(Tenant::class)->run($this->mine, $work);
    }

    /**
     * @param  array<string, mixed>  $typed
     * @return TestResponse<Response>
     */
    private function draft(array $typed): TestResponse
    {
        RateLimiter::clear(md5('looks'.$this->owner->id));

        return $this->postJson(self::AT.'/draft', $typed);
    }

    /**
     * @param  array<string, mixed>  $other
     * @return array<string, mixed>
     */
    private function form(array $other = []): array
    {
        $seen = '';
        $this->get(self::AT)->assertInertia(function (Page $page) use (&$seen): void {
            $seen = $page->toArray()['props']['now']['seen'];
        });

        return ['look' => 'orchard', 'headline' => 'Honey from the village', 'intro' => 'Two kinds.', 'categories' => ['Honey', '', 'Ghee'], 'delivery_dhaka' => '70', 'delivery_outside' => '130', 'show_phone' => true, 'seen' => $seen, ...$other];
    }

    private function writer(callable $says): void
    {
        $this->app->instance(Writer::class, new class($says) implements Writer
        {
            /** @param  callable(array<string, string>): Written  $says */
            public function __construct(private $says) {}

            public function isThere(): bool
            {
                return true;
            }

            public function product(array $facts, ?string $photo, array $without = []): Written
            {
                throw new WriterFailed('off');
            }

            public function shop(array $facts): Written
            {
                return ($this->says)($facts);
            }

            public function lines(array $facts): Written
            {
                throw new WriterFailed('off');
            }

            public function design(array $facts): Written
            {
                throw new WriterFailed('off');
            }
        });
    }

    /** @return array<string, array{string, string}> */
    public static function briefs(): array
    {
        return [
            'Bangla' => ['টাঙ্গাইলের তাঁতের শাড়ি আর থ্রি-পিস বিক্রি করি, ঈদে বেশি চলে', 'loom'],
            'Bangla in Latin letters' => ['amar gramer khati modhu ar ghee, sathe kichu achar', 'orchard'],
            'English' => ['I sell phone chargers, earphones and smart watches', 'reading'],
        ];
    }

    #[DataProvider('briefs')]
    public function test_three_ways_to_say_it_each_give_a_working_shop(string $about, string $look): void
    {
        foreach ([new PracticeWriter, new NoWriter] as $writer) {
            $this->app->instance(Writer::class, $writer);
            $draft = $this->draft(['about' => $about])->assertOk()->assertJsonPath('look', $look)->assertJsonPath('written', $writer->isThere())->json();
            $this->assertNotSame('', $draft['headline']);
            $this->assertGreaterThan(1, count($draft['categories']));
        }

        $this->post(self::AT, $this->form(['look' => $draft['look'], 'headline' => $draft['headline'], 'intro' => $draft['intro'], 'categories' => $draft['categories']]))
            ->assertSessionHasNoErrors()->assertRedirect('/s/rongdhonu');

        // The owner sees it with samples, and nothing of them is in the shop.
        $link = $this->get('/s/rongdhonu/preview')->headers->get('Location');
        $pass = explode('pass=', (string) $link)[1];
        $this->withUnencryptedCookie('preview', $pass)->get((string) preg_replace('~/preview.*~', '/', (string) $link))->assertOk()->assertSee(Words::clean($draft['headline']))->assertSee(__('shopfront.sample.sari'));
        $this->assertSame([0, count($draft['categories'])], $this->inShop(fn () => [Product::query()->count(), Category::query()->count()]));
    }

    public function test_a_site_that_is_no_shop_begins_with_its_own_words_and_form(): void
    {
        $this->app->instance(Writer::class, new NoWriter);
        foreach (['restaurant' => 4, 'school' => 1, 'doctor' => 2, 'travel' => 3, 'news' => null, 'company' => 1] as $site => $asks) {
            $draft = $this->draft(['site' => $site])->assertOk()->assertJsonPath('site', $site)->assertJsonPath('categories', [])->json();
            $this->inShop(fn () => ShopFront::mine()->update(['sections' => [['id' => 'main', 'kind' => 'main', 'goods' => Design::NEWEST]]]));
            $this->post(self::AT, $this->form(['headline' => $draft['headline'], 'intro' => $draft['intro'], 'categories' => [], 'delivery_dhaka' => '', 'delivery_outside' => '', 'site' => $site, 'sells' => false]))->assertSessionHasNoErrors()->assertRedirect('/s/rongdhonu');
            $front = $this->inShop(fn () => ShopFront::mine());
            $this->assertSame([$site, false, $asks], [$front->site->value, $front->sells, $front->form() === null ? null : count($front->form()['ask'])]);
            // What we put in stands up to the same check as what a seller puts in.
            $this->inShop(fn () => $this->assertEquals($front->sections, app(LiveDesign::class)->now()->sections));
        }
        // Somebody who tries one kind after the other gets only what belongs to the last one.
        $use = function (array $more): ShopFront {
            $this->post(self::AT, $this->form(['categories' => [], 'delivery_dhaka' => '', 'delivery_outside' => ''] + $more))->assertSessionHasNoErrors();

            return $this->inShop(fn () => ShopFront::mine());
        };
        $use(['site' => 'restaurant', 'sells' => true]);
        $this->assertSame(['date', 'time'], $use(['site' => 'doctor', 'sells' => false])->form()['ask'] ?? null);
        $front = $use([]);
        $this->assertSame(['shop', true, null], [$front->site->value, $front->sells, $front->form()]);
        $this->draft(['site' => 'company', 'about' => 'We repair lifts in Khulna.'])->assertJsonPath('intro', 'We repair lifts in Khulna.');
        $this->draft(['site' => 'shop'])->assertUnprocessable();
        $this->draft([])->assertUnprocessable();
    }

    public function test_a_new_shop_begins_here_and_may_do_it_later(): void
    {
        $this->get(self::AT)->assertInertia(fn (Page $page) => $page->component('shops/begin')->where('phone', '01712000001')->has('kinds', 8)->where('now.show_phone', false));
        $this->get('/s/rongdhonu')->assertInertia(fn (Page $page) => $page->where('fresh', true));
        $this->post(self::AT, $this->form())->assertRedirect('/s/rongdhonu');
        $this->get('/s/rongdhonu')->assertInertia(fn (Page $page) => $page->where('fresh', false)->where('ready.delivery', true));
    }

    public function test_what_the_owner_says_yes_to_is_written(): void
    {
        $this->inShop(fn () => Category::query()->create(['name' => 'HONEY']));
        $this->post(self::AT, $this->form(['categories' => ['Honey', null, ' Ghee ', 'ghee']]))->assertSessionHasNoErrors();
        $this->inShop(function (): void {
            $front = ShopFront::mine();
            $this->assertSame(['orchard', 'Honey from the village', 'Two kinds.', 7000, 13000, '+8801712000001', true],
                [$front->look, $front->headline, $front->intro, $front->delivery_dhaka, $front->delivery_outside, $front->phone, $front->show_phone]);
            $this->assertSame(['Ghee', 'HONEY'], Category::query()->orderBy('name')->pluck('name')->all());
            $told = (string) json_encode(DB::table('audit_entries')->where('action', 'shop.arranged')->get());
            $this->assertStringContainsString('Ghee', $told);
            $this->assertStringNotContainsString('1712000001', $told);
        });
    }

    public function test_charges_and_phone_are_asked_and_never_guessed(): void
    {
        $this->post(self::AT, $this->form(['delivery_dhaka' => '', 'delivery_outside' => '', 'show_phone' => false]))->assertSessionHasNoErrors();
        $this->inShop(fn () => $this->assertSame([null, null, null, false], array_values(ShopFront::mine()->only('delivery_dhaka', 'delivery_outside', 'phone', 'show_phone'))));

        $this->post(self::AT, $this->form(['delivery_dhaka' => '60', 'delivery_outside' => '']))->assertSessionHasErrors('delivery_outside');
        $this->post(self::AT, $this->form(['delivery_dhaka' => 'free']))->assertSessionHasErrors('delivery_dhaka');
        $this->post(self::AT, $this->form(['delivery_dhaka' => '10001']))->assertSessionHasErrors('delivery_dhaka');
        $this->post(self::AT, $this->form(['look' => 'other']))->assertSessionHasErrors('look');
        $this->post(self::AT, $this->form(['categories' => array_fill(0, 7, 'a')]))->assertSessionHasErrors('categories');
    }

    public function test_a_page_that_stayed_open_undoes_nothing(): void
    {
        $old = $this->form();
        $this->inShop(fn () => ShopFront::mine()->update(['headline' => 'Newer']));
        $this->post(self::AT, $old)->assertSessionHasErrors('seen');

        $old = $this->form();
        $this->mine->update(['status' => 'live']);
        $this->post(self::AT, $old)->assertRedirect('/s/rongdhonu/look');
        $this->get(self::AT)->assertRedirect('/s/rongdhonu');
        $this->inShop(fn () => $this->assertSame(['Newer', 0], [ShopFront::mine()->headline, Category::query()->count()]));
    }

    public function test_without_a_writer_there_is_still_a_shop(): void
    {
        $this->draft(['about' => 'practice away, ami saree bechi'])->assertOk()->assertJsonPath('written', false)->assertJsonPath('look', 'loom');
        $this->draft(['kind' => 'books'])->assertOk()->assertJsonPath('written', false)->assertJsonPath('look', 'reading');
        $this->draft(['about' => 'xyz'])->assertOk()->assertJsonPath('categories', []);
        $this->draft([])->assertJsonValidationErrors('about');
        $this->draft(['kind' => 'gold'])->assertJsonValidationErrors('kind');
        // A tap asks nobody. An answer without one category is no answer, and neither is counted for the owner.
        $this->assertSame(['failed', 'failed'], $this->inShop(fn () => Writing::query()->where('kind', 'shop')->orderBy('state')->pluck('state')->all()));

        $this->inShop(fn () => Writing::query()->insert(array_fill(0, DayBook::A_DAY, ['shop_id' => $this->mine->id, 'user_id' => $this->owner->id, 'kind' => 'product', 'state' => 'done'])));
        $this->draft(['about' => 'I sell books'])->assertOk()->assertJsonPath('written', false)->assertJsonPath('look', 'reading');
    }

    public function test_what_the_writer_says_is_cleaned(): void
    {
        $this->writer(fn (array $facts) => new Written([
            'headline' => '<b>Honey</b> from the village.', 'intro' => 'Pure honey. It cures cough. Call 01712345678 now. See www.evil.com today.',
            'categories' => ['Honey', 'honey', ['x'], 'Cures cough', 'www.evil.com', 'Ghee', 'A1', 'B1', 'C1', 'D1', 'E1'], 'look' => 'evil',
        ]));
        $this->draft(['about' => 'modhu'])->assertOk()->assertExactJson([
            'look' => 'orchard', 'headline' => 'Honey from the village', 'intro' => 'Pure honey.', 'categories' => ['Honey', 'Ghee', 'A1', 'B1', 'C1', 'D1'], 'written' => true, 'site' => null, 'sells' => true,
        ]);

        foreach ([[], ['headline' => 'Cures cough', 'categories' => ['Honey']], ['headline' => 'Honey', 'categories' => 'Honey now www.evil.com'], ['headline' => ['x'], 'categories' => null]] as $odd) {
            $this->writer(fn () => new Written($odd, 5, 5));
            $this->draft(['about' => 'modhu'])->assertOk()->assertJsonPath('written', false)->assertJsonPath('look', 'orchard');
        }
    }

    public function test_a_guess_is_not_told_as_a_choice(): void
    {
        $told = [];
        $this->writer(function (array $facts) use (&$told): Written {
            $told[] = $facts['kind_that_was_tapped'];

            return new Written(['headline' => 'Honey', 'intro' => 'Honey.', 'categories' => ['Honey']]);
        });
        $this->draft(['about' => 'modhu'])->assertOk();
        $this->draft(['about' => 'modhu', 'kind' => 'food'])->assertOk();
        $this->assertSame(['', 'food'], $told);
    }

    public function test_only_the_owner_of_this_shop_sets_it_up(): void
    {
        $form = $this->form();
        $manager = $this->person('+8801712000003', 'Rafi');
        $this->seat($this->mine, $manager, Role::Manager);
        foreach ([[$manager, 403], [$this->person('+8801712000004'), 404]] as [$who, $code]) {
            $this->actingAs($who)->get(self::AT)->assertStatus($code);
            $this->actingAs($who)->post(self::AT, $form)->assertStatus($code);
            $this->actingAs($who)->postJson(self::AT.'/draft', ['kind' => 'food'])->assertStatus($code);
        }
        $this->inShop(fn () => $this->assertNull(ShopFront::mine()->headline));
    }

    public function test_the_address_of_an_old_site_is_carried_over(): void
    {
        $this->get('/s/rongdhonu/products/import?address=rongdhonushari.com')->assertInertia(fn (Page $page) => $page->where('typed', 'rongdhonushari.com'));
        $this->get('/s/rongdhonu/products/import?address[]=x')->assertInertia(fn (Page $page) => $page->where('typed', ''));
    }

    public function test_words_are_found_as_words(): void
    {
        foreach (['বাচ্চাদের খেলনা' => 'children', 'Orders are pending, telephone us' => null, 'hater kaj kora kantha' => 'home', 'সাবান ও আতর' => 'beauty', 'বইয়ের দোকান' => 'books', 'panjabis and shirts' => 'clothes', 'আমি বইয়ের দোকান চালাই' => 'books', 'চাল আর ডাল' => 'food', 'চালের গুঁড়া' => 'food'] as $text => $kind) {
            $this->assertSame($kind, Kind::in(Words::clean($text))?->value, $text);
        }
    }

    public function test_a_question_after_the_page_expired_gets_a_plain_answer(): void
    {
        Route::post('/expired-for-test', fn () => throw new TokenMismatchException);

        $this->postJson('/expired-for-test')->assertStatus(419)->assertExactJson(['message' => __('ui.page_expired')]);
        $this->from('/start')->post('/expired-for-test')->assertRedirect('/start')->assertSessionHas('note', __('ui.page_expired'));
    }
}
