<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Catalogue\Models\Category;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Design\Drafts;
use App\Modules\Design\Jobs\WorkOnWish;
use App\Modules\Design\Models\Add;
use App\Modules\Design\Models\Turn;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Modules\Writing\PracticeWriter;
use App\Modules\Writing\Writer;
use App\Modules\Writing\Written;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Page;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** A new product or category from the chat: a card first, and nothing is saved before a yes. */
final class ChatAddTest extends TestCase
{
    private User $owner;

    private Shop $mine;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('photos');
        Queue::fake([WorkOnWish::class]);
        $this->app->instance(Writer::class, new PracticeWriter);
        $this->owner = $this->person();
        $this->mine = $this->shop($this->owner);
        $this->actingAs($this->owner);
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

    /** @param list<array<string, mixed>>|null $steps what the writer answers, or null for its own idea */
    private function say(string $said, ?array $steps = null, ?UploadedFile $photo = null): Turn
    {
        $steps === null || $this->mock(Writer::class, function (MockInterface $writer) use ($steps): void {
            $writer->allows(['isThere' => true, 'design' => new Written(['steps' => $steps], 10, 10)]);
        });
        $this->post('/s/rongdhonu/look/say', ['seen' => $this->inShop(fn () => Turn::withDraft()->id ?? 0), 'said' => $said, 'file' => $photo])->assertSessionHasNoErrors();
        $turn = $this->inShop(fn () => Turn::query()->latest('id')->firstOrFail());
        $as = $this->inShop(fn () => Member::query()->where('user_id', $turn->user_id)->firstOrFail());
        app(Tenant::class)->forget();
        $this->app->call([new WorkOnWish($this->mine->id, $turn->id, $as->id), 'handle']);

        return $this->inShop(fn () => Turn::query()->findOrFail($turn->id));
    }

    /**
     * @param  array<string, mixed>  $more
     * @return array<string, mixed>
     */
    private static function saree(array $more = []): array
    {
        return ['do' => 'product_add', 'name' => 'Red saree', 'amount' => '1850', ...$more];
    }

    /** @return list<string> */
    private function why(Turn $turn): array
    {
        return array_values(array_filter(array_map(fn (array $line) => $line['with']['why'] ?? null, $turn->answer ?? [])));
    }

    /** @param class-string<Model> $model */
    private function inAll(string $model): int
    {
        return $this->inShop(fn () => $model::query()->count());
    }

    /** @return TestResponse<Response> */
    private function answer(Turn $turn, string $button = 'yes'): TestResponse
    {
        return $this->post("/s/rongdhonu/look/adds/$turn->id/$button");
    }

    public function test_a_product_is_only_a_card_until_there_is_a_yes(): void
    {
        $this->inShop(fn () => Category::query()->create(['name' => 'Saree']));
        $turn = $this->say('new product "Red cotton saree" in Saree, price 1,850, offer 1,650, stock 12', null, UploadedFile::fake()->image('a.jpg', 900, 700));
        $this->assertSame('done', $turn->state);
        $this->assertNull($turn->draft);
        $this->assertSame(0, $this->inAll(Product::class));

        $this->get('/s/rongdhonu/look')->assertOk()->assertInertia(fn (Page $page) => $page
            // A plain day, as the page writes it out.
            ->where('chat.until', now('Asia/Dhaka')->addDays(89)->format('Y-m-d'))
            ->where('chat.turns.0.adds.state', 'open')
            ->where('chat.turns.0.adds.rows.0.name', 'Red cotton saree')
            ->where('chat.turns.0.adds.rows.0.category', 'Saree')
            ->where('chat.turns.0.adds.rows.0.price', 185000)
            ->where('chat.turns.0.adds.rows.0.offer', 165000)
            ->where('chat.turns.0.adds.rows.0.pieces', 12)
            ->where('chat.turns.0.adds.rows.0.photo', fn (?string $url) => $url !== null)->etc());

        $this->answer($turn)->assertSessionHasNoErrors();
        $this->inShop(function () use ($turn): void {
            $product = Product::query()->with(['variants.level', 'photos', 'category'])->sole();
            $this->assertSame(['Red cotton saree', 'draft', 'Saree'], [$product->name, $product->status, $product->category?->name]);
            $kind = $product->variants->sole();
            $this->assertSame([185000, 165000, 12, true], [$kind->price, $kind->offer_price, $kind->level->on_hand, $kind->level->counted]);
            // It has a picture of its own, and the one of the wish is gone.
            $this->assertNotSame($turn->photo['path'] ?? null, $product->photos->sole()->path);
            Storage::disk('photos')->assertExists($product->photos->sole()->path.'-320.webp');
            Storage::disk('photos')->assertMissing(($turn->photo['path'] ?? '').'-320.webp');
            $this->assertSame([$product->id, 'done'], [Add::query()->sole()->product_id, Add::query()->sole()->state]);
        });
        // Buyers do not see it yet.
        $this->get('http://rongdhonu.localhost/')->assertDontSee('Red cotton saree');
    }

    public function test_a_second_yes_makes_no_second_product(): void
    {
        $turn = $this->say('red saree 1850', [self::saree()]);
        $this->answer($turn)->assertSessionHasNoErrors();
        $this->answer($turn)->assertSessionHasErrors('adds');
        $this->answer($turn, 'no')->assertSessionHasErrors('adds');
        $this->assertSame(1, $this->inAll(Product::class));
    }

    public function test_a_no_and_a_late_yes_save_nothing(): void
    {
        $photo = fn () => UploadedFile::fake()->image('a.jpg', 400, 400);
        $turn = $this->say('red saree 1850', [self::saree()], $photo());
        $this->answer($turn, 'no')->assertSessionHasNoErrors();
        Storage::disk('photos')->assertMissing(($turn->photo['path'] ?? '').'-320.webp');

        $turn = $this->say('red saree 1850', [self::saree()], $photo());
        $this->travel(31)->minutes();
        $this->get('/s/rongdhonu/look')->assertInertia(fn (Page $page) => $page->where('chat.turns.1.adds.state', 'old')->etc());
        $this->answer($turn)->assertSessionHasErrors('adds');
        $this->assertSame(0, $this->inAll(Product::class));
    }

    public function test_only_a_number_that_was_typed_becomes_a_price_or_a_stock(): void
    {
        $this->assertSame(['number'], $this->why($this->say('red saree 1850', [self::saree(['amount' => '1950'])])));
        $this->assertSame(['number'], $this->why($this->say('red saree 1850', [self::saree(['pieces' => '10'])])));
        $this->assertSame(['number'], $this->why($this->say('red saree 1850', [self::saree(['offer_amount' => '1500'])])));
        $this->assertSame(['add_price'], $this->why($this->say('red saree', [self::saree(['amount' => null])])));
        $this->assertSame(0, $this->inAll(Add::class));
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function wrong(): array
    {
        return [
            'price of nothing' => [['amount' => '0'], 'price_zero'],
            'offer above the price' => [['offer_amount' => '2000'], 'offer_over'],
            'offer like the price' => [['offer_amount' => '1850'], 'offer_over'],
            'half a piece' => [['pieces' => '2.5'], 'pieces'],
            'far too many pieces' => [['pieces' => '5000000'], 'pieces'],
            'no name' => [['name' => ''], 'add_name'],
            'a name that is a list' => [['name' => ['x']], 'add_name'],
            'a name with a stranger\'s number' => [['name' => 'Call 01712345678'], 'add_name'],
            'a name that heals' => [['name' => 'ডায়াবেটিস সারায় মধু'], 'unproved'],
            'a category of nobody' => [['category' => 999999], 'category'],
        ];
    }

    /** @param array<string, mixed> $more */
    #[DataProvider('wrong')]
    public function test_what_makes_no_sense_gives_no_card_and_costs_nothing(array $more, string $why): void
    {
        $turn = $this->say('red saree 1850 0 2000 2.5 5000000', [self::saree($more)]);
        $this->assertSame([$why], $this->why($turn));
        $this->assertSame(0, $turn->used);
        $this->assertSame(0, $this->inAll(Add::class));
    }

    public function test_a_text_that_heals_is_left_out_of_the_card(): void
    {
        $this->say('honey 500', [['do' => 'product_add', 'name' => 'মধু', 'amount' => '500', 'text' => 'সুন্দরবনের মধু। ডায়াবেটিস সারায়।']]);
        $this->assertSame('সুন্দরবনের মধু।', $this->inShop(fn () => Add::query()->sole()->text));
    }

    public function test_a_category_is_added_once(): void
    {
        $turn = $this->say('new category "Shoes"');
        $this->assertSame(0, $this->inAll(Category::class));
        $this->answer($turn)->assertSessionHasNoErrors();
        $this->assertSame(['Shoes'], $this->inShop(fn () => Category::query()->pluck('name')->all()));
        $this->assertSame(['same_already'], $this->why($this->say('new category "shoes"')));
    }

    public function test_a_product_goes_into_the_new_category_of_the_same_wish(): void
    {
        $turn = $this->say('shoes 900', [self::saree(['name' => 'Loafer', 'amount' => '900', 'group' => 'Shoes']), ['do' => 'category_add', 'name' => 'Shoes']]);
        $this->answer($turn)->assertSessionHasNoErrors();
        $this->assertSame(1, $this->inAll(Category::class));
        $this->assertSame('Shoes', $this->inShop(fn () => Product::query()->sole()->category?->name));
    }

    public function test_five_at_once_and_a_photo_only_when_it_is_clear_whose_it_is(): void
    {
        $steps = array_map(fn (int $i) => self::saree(['name' => "Saree $i"]), range(1, 6));
        $turn = $this->say('six sarees 1850', $steps, UploadedFile::fake()->image('a.jpg', 400, 400));
        $this->assertSame(['many_adds'], $this->why($turn));
        $this->assertContains('add_photo', array_column($turn->answer ?? [], 'say'));
        $this->assertSame(5, $this->inShop(fn () => Add::query()->where('with_photo', false)->count()));
        Storage::disk('photos')->assertMissing(($turn->photo['path'] ?? '').'-320.webp');
        $this->answer($turn)->assertSessionHasNoErrors();
        $this->assertSame(5, $this->inAll(Product::class));
    }

    public function test_a_photo_that_the_design_shows_stays(): void
    {
        $turn = $this->say('red saree 1850, photo on top', [self::saree(), ['do' => 'photo']], UploadedFile::fake()->image('a.jpg', 900, 700));
        $this->answer($turn)->assertSessionHasNoErrors();
        Storage::disk('photos')->assertExists(($turn->photo['path'] ?? '').'-320.webp');
        $this->assertSame(1, $this->inShop(fn () => Product::query()->sole()->photos()->count()));
    }

    public function test_one_step_back_takes_the_card_back_too(): void
    {
        $turn = $this->say('red saree 1850, green', [self::saree(), ['do' => 'colour', 'colour' => '#1f6b3b']]);
        $this->inShop(fn () => app(Drafts::class)->undo($turn->id));
        $this->answer($turn)->assertSessionHasErrors('adds');
        $this->assertSame(0, $this->inAll(Product::class));
    }

    public function test_who_may_not_touch_products_gets_no_card_and_cannot_say_yes(): void
    {
        $card = $this->say('red saree 1850', [self::saree()]);
        $helper = $this->person('+8801712000088', 'Rina');
        $seat = $this->seat($this->mine, $helper, Role::Packer);
        $this->inShop(fn () => $seat->adjustments()->create(['permission' => Permission::Design, 'allowed' => true]));
        $this->actingAs($helper);
        $this->answer($card)->assertForbidden();
        $this->get('/s/rongdhonu/look')->assertInertia(fn (Page $page) => $page->where('chat.turns.0.adds', null)->etc());
        $this->assertSame(['no_right'], $this->why($this->say('red saree 1850', [self::saree()])));
        $this->assertSame(0, $this->inAll(Product::class));
    }

    public function test_a_card_of_another_shop_does_not_exist_here(): void
    {
        $card = $this->say('red saree 1850', [self::saree()]);
        $stranger = $this->person('+8801712000099', 'Karim');
        $this->shop($stranger, 'other');
        $this->actingAs($stranger)->post("/s/other/look/adds/$card->id/yes")->assertNotFound();
        $this->assertSame('open', $this->inShop(fn () => Add::query()->sole()->state));
    }

    public function test_what_was_answered_cannot_be_opened_again_or_rewritten(): void
    {
        $card = $this->say('red saree 1850', [self::saree()]);
        $this->answer($card)->assertSessionHasNoErrors();
        foreach (['state' => 'open', 'price' => 1] as $column => $value) {
            $refused = false;
            try {
                $this->inShop(fn () => DB::transaction(fn () => Add::query()->toBase()->update([$column => $value])));
            } catch (QueryException) {
                $refused = true;
            }
            $this->assertTrue($refused, $column);
        }
    }

    public function test_a_wish_that_is_taken_back_leaves_no_photo_behind(): void
    {
        $turn = $this->say('red shawl 1850, green', [['do' => 'product_add', 'name' => 'Red shawl', 'amount' => '1850'], ['do' => 'colour', 'colour' => '#1f6b3b']], UploadedFile::fake()->image('a.jpg', 400, 400));
        $this->assertNotSame([], Storage::disk('photos')->allFiles());
        $this->inShop(fn () => app(Drafts::class)->undo($turn->id));
        $this->assertSame([], Storage::disk('photos')->allFiles());
    }
}
