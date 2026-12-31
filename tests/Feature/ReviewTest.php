<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Couriers\Enums\Phase;
use App\Modules\Couriers\Models\CourierAccount;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Actions\TakePart;
use App\Modules\Orders\Actions\WriteOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\StaffOrder;
use App\Modules\Reviews\Review;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** Only somebody who bought it can say how it was. */
final class ReviewTest extends TestCase
{
    private const SHOP = 'http://rongdhonu.poshora.test';

    private const AT = '/s/rongdhonu/reviews';

    private User $owner;

    private Shop $shop;

    private Variant $saree;

    private Variant $mug;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private_photos');
        $this->owner = $this->person();
        $this->shop = $this->shop($this->owner);
        $this->enter();
        $this->shop->update(['status' => 'live']);
        [$this->saree, $this->mug] = array_map(function (string $name): Variant {
            $size = Variant::query()->create(['product_id' => Product::query()->create(['name' => $name, 'status' => 'live'])->id, 'price' => 50000]);
            app(StockBook::class)->move($size->id, Kind::Opening, 120);

            return $size;
        }, ['Red saree', 'Blue mug']);
    }

    private function enter(): void
    {
        app(Tenant::class)->actAs($this->owner->id);
        app(Tenant::class)->enter($this->shop);
    }

    /** Written like one of the shop page, unless said otherwise. */
    private function order(OrderState $to = OrderState::Delivered, string $name = 'Mst. Labonee Akter', string $source = 'shop'): Order
    {
        // @phpstan-ignore argument.type (the page of the shop has its own way in)
        $order = app(WriteOrder::class)->take(new StaffOrder(new Buyer($name, '+8801819336200', 'House 14', 'dhaka'), Basket::of([$this->saree->id => 2, $this->mug->id => 1]), 7000, 0, 157000), $source, (string) Str::uuid());
        foreach ([OrderState::Confirmed, OrderState::Packed, OrderState::Sent, OrderState::Delivered, OrderState::Returned] as $step) {
            $order = app(MoveOrder::class)($order->id, $step, $order->version, true);
            if ($step === $to) {
                break;
            }
        }

        return $order;
    }

    /** @param array<string, mixed> $data
     * @return TestResponse<Response> */
    private function say(Order $order, array $data = [], ?Variant $about = null): TestResponse
    {
        $page = $this->post(self::SHOP."/o/$order->token/review/".($about ?? $this->saree)->product_id, $data + ['stars' => '5', 'name' => 'Labonee', 'body' => 'The colour is like the photo.']);
        $this->back();

        return $page;
    }

    /** @return TestResponse<Response> */
    private function look(string $path): TestResponse
    {
        $page = $this->get(self::SHOP.$path);
        $this->back();

        return $page;
    }

    private function back(): void
    {
        app('url')->setRequest(Request::create((string) config('app.url')));
        $this->enter();
    }

    public function test_a_buyer_writes_and_everybody_reads_it(): void
    {
        $order = $this->order();
        $this->look("/o/$order->token")->assertOk()->assertSee(__('shopfront.review.about', ['name' => 'Red saree']))->assertSee(__('shopfront.review.about', ['name' => 'Blue mug']));
        // The title before a name is no name.
        $this->look("/o/$order->token/review/{$this->saree->product_id}")->assertOk()->assertSee('value="Labonee"', false);
        $this->look('/product/'.$this->saree->product_id)->assertDontSee(__('shopfront.review.title'))->assertDontSee('aggregateRating');

        $this->say($order, ['stars' => '4', 'photos' => [UploadedFile::fake()->image('a.jpg', 900, 900)]])->assertRedirect(self::SHOP."/o/$order->token#review");
        $review = Review::query()->sole();
        $this->assertSame([4, 'Labonee', 'shown', 1], [$review->stars, $review->name, $review->state, count($review->photos)]);
        $page = $this->look('/product/'.$this->saree->product_id)->assertSee('The colour is like the photo.')->assertSee('"ratingValue":4', false)->assertSee('"reviewCount":1', false)->assertDontSee('Akter')->assertDontSee('01819336200');
        $page->assertSee("/review/$review->id/0", false);
        $this->look("/review/$review->id/0")->assertOk()->assertHeader('Content-Type', 'image/webp')->assertHeader('X-Content-Type-Options', 'nosniff');
        foreach (["/review/$review->id/1", '/review/999999/0'] as $path) {
            $this->look($path)->assertNotFound();
        }
        // Once for a product of an order.
        $this->say($order)->assertRedirect(self::SHOP."/o/$order->token#review");
        $this->look("/o/$order->token")->assertSee(__('shopfront.review.thanks'))->assertDontSee(__('shopfront.review.about', ['name' => 'Red saree']));
        $this->assertSame(1, Review::query()->count());
    }

    public function test_nobody_else_can_write_one(): void
    {
        foreach ([OrderState::Sent, OrderState::Returned] as $state) {
            $order = $this->order($state);
            $this->look("/o/$order->token/review/{$this->saree->product_id}")->assertRedirect();
            $this->say($order);
        }
        $order = $this->order();
        $other = Variant::query()->create(['product_id' => Product::query()->create(['name' => 'Never bought', 'status' => 'live'])->id, 'price' => 50000]);
        $this->say($order, [], $other);
        $this->say($order, [], $this->saree)->assertRedirect();
        $this->post(self::SHOP.'/o/'.str_repeat('a', 32)."/review/{$this->saree->product_id}", ['stars' => '5'])->assertNotFound();
        $this->back();

        // A piece that went back at the door is not the buyer's.
        $part = $this->order(OrderState::Sent);
        $part = app(TakePart::class)($part->id, [$this->mug->id => 1], 107000, $part->version);
        $this->say($part, [], $this->mug);
        $this->assertSame([[$order->id, $this->saree->product_id]], Review::query()->get()->map(fn (Review $one) => [$one->order_id, $one->product_id])->all());

        $this->travel(91)->days();
        $this->say($part, [], $this->saree);
        $this->assertSame(1, Review::query()->count());
    }

    public function test_an_order_the_shop_wrote_needs_the_word_of_a_courier(): void
    {
        $order = $this->order(source: 'hand');
        $this->say($order);
        $this->assertSame(0, Review::query()->count());
        $account = CourierAccount::query()->create(['courier' => 'steadfast', 'keys' => ['api_key' => 'x', 'secret_key' => 'y'], 'key_end' => 'x', 'door' => 'd', 'door_hash' => hash('sha256', 'd'), 'door_secret' => 's']);
        foreach (['typed' => [], 'moving' => ['account_id' => $account->id, 'outside_id' => '1', 'phase' => Phase::Moving, 'said_at' => now()], 'arrived' => ['account_id' => $account->id, 'outside_id' => '2', 'phase' => Phase::Delivered, 'said_at' => now()]] as $ref => $more) {
            $sent = $this->order(OrderState::Packed, source: 'message');
            Parcel::query()->create($more + ['order_id' => $sent->id, 'courier' => 'steadfast', 'ref' => $ref, 'state' => 'booked', 'code' => "SF$ref"]);
            foreach ([OrderState::Sent, OrderState::Delivered] as $step) {
                $sent = app(MoveOrder::class)($sent->id, $step, $sent->refresh()->version, true);
            }
            $this->say($sent);
            // Only the last one has the word of the courier.
            $this->assertSame($ref === 'arrived' ? [$sent->id] : [], Review::query()->pluck('order_id')->all(), $ref);
        }
    }

    public function test_a_waiting_review_counts_in_the_average(): void
    {
        $this->say($this->order(), ['stars' => '5', 'body' => 'Lovely']);
        $this->say($this->order(), ['stars' => '1', 'body' => 'They said it cures diabetes. A lie.']);
        $this->look('/product/'.$this->saree->product_id)->assertSee('"ratingValue":3', false)->assertSee('"@context":"https://schema.org"', false)->assertSee(__('shopfront.review.hidden', ['count' => 1]))->assertDontSee('A lie');
    }

    public function test_the_database_lets_not_even_the_shop_write_or_change_one(): void
    {
        $sent = $this->order(OrderState::Sent);
        $done = $this->order();
        $new = fn (Order $order, array $more = []) => DB::table('reviews')->insert($more + ['shop_id' => $this->shop->id, 'order_id' => $order->id, 'product_id' => $this->saree->product_id, 'stars' => 5, 'name' => 'Fake']);
        $this->assertSame('PS006', $this->fault(fn () => $new($sent)));
        $this->assertSame('23514', $this->fault(fn () => $new($done, ['stars' => 6])));
        $this->assertSame('PS006', $this->fault(fn () => $new($done, ['state' => 'hidden', 'reason' => 'other'])));
        $new($done);
        foreach ([['stars' => 1], ['words' => 'x'], ['name' => 'x'], ['created_at' => now()]] as $change) {
            $this->assertSame('42501', $this->fault(fn () => DB::table('reviews')->update($change)));
        }
        $this->assertSame('42501', $this->fault(fn () => DB::table('reviews')->delete()));
        $this->assertSame('23514', $this->fault(fn () => DB::table('reviews')->update(['state' => 'hidden'])));
        $this->assertSame('PS006', $this->fault(fn () => DB::table('reviews')->update(['state' => 'held'])));
    }

    /** @param \Closure(): mixed $work */
    private function fault(\Closure $work): ?string
    {
        try {
            DB::transaction($work);
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }

        return null;
    }

    public function test_what_is_missing_or_dangerous_is_said(): void
    {
        $order = $this->order();
        $numbers = ['Call 01819 336 200', '০১৮১৯৩৩৬২০০', "0\u{200B}1\u{200B}8\u{200B}1\u{200B}9336200", '0,1,8,1,9,3,3,6,2,0,0', '０１８１９３３６２００', '٠١٨١٩٣٣٦٢٠٠',
            '017.....12345678', '017x12345678', '017     12345678', '+880 1819-336200', '88 01819 336200', '1819336200', '02-9123456', '+91 98765 43210',
            '5017-12345678', '1712-345678', '1819 336 200', '1819-33-62-00',
            '1712/345678', '1712x345678', '1712,345678', '50 1712-345678', '50 17-12345678', 'O1712-345678', '1712 34 56 78', '5.0 1 7 12345678', '3,0 1712 345678', '5.0 1712 345 678', '4.0-1-7-1-2-3-4-5-6-7-8', '5.01712345678', '01712 5.0 1234', '017 5.0 123 456', '01 3.0 123 4567', "01712\u{3164}345678"];
        foreach ([['stars' => '0'], ['stars' => ['5']], ['stars' => '6'], ['name' => ' '], ['name' => $numbers[0]], ...array_map(fn (string $text) => ['body' => $text], $numbers), ['photos' => [UploadedFile::fake()->create('a.pdf', 10)]], ['photos' => array_fill(0, 4, UploadedFile::fake()->image('a.jpg'))]] as $i => $bad) {
            $this->say($order, $bad)->assertStatus(422);
            // So many tries in a row would be stopped.
            Cache::flush();
        }
        $this->assertSame(0, Review::query()->count());
        $this->assertSame([], Storage::disk('private_photos')->allFiles());
        foreach (['Ordered 28-12-2026, 3 pieces, all good', 'Paid 1500 + 120, size 38, 40, 42', 'অর্ডার 1/1/2027, পেলাম 3/1/2027',
            'Sizes 38 40 42 44 46', 'Order no 100234567', 'Paid 1200, 1500, 1350, 1600', 'Came 2026-12-28 14:30',
            'Sizes 14 16 18 20 22', 'Bought here in 2015, 2016 and 2017', 'Here since 2015 2016 2017 2018', 'Paid 1500, 1800, 20 less', 'Paid 1500 + 1800 + 20', '1200 1500 1800 2000',
            '5.0! 1500 + 1350 = 2850', 'Ordered 03-12-26 1500 taka', '01-3-2026, 1200 taka', 'Sizes 0-3 3-6 6-9 9-12 months', '08 10 12 14 16', '4.0 (1500, 1350, 1200)', '5.0! Paid 1500'] as $fine) {
            $this->say($this->order(), ['body' => $fine])->assertRedirect();
        }
        $this->say($order, ['body' => '<script>alert(1)</script> 100 taka, size 38, bought 2 of 3']);
        $this->look('/product/'.$this->saree->product_id)->assertDontSee('<script>alert(1)', false)->assertSee('&lt;script&gt;alert(1)', false);
    }

    public function test_a_word_that_needs_a_proof_waits_for_the_shop_also_in_a_name(): void
    {
        $this->say($this->order(), ['body' => 'It cures diabetes in a week']);
        $this->say($this->order(), ['name' => 'Cures diabetes', 'body' => 'Good']);
        $this->assertSame(['held', 'held'], Review::query()->pluck('state')->all());
        $this->look('/product/'.$this->saree->product_id)->assertDontSee('cures diabetes')->assertSee(__('shopfront.review.hidden', ['count' => 2]));

        $rows = $this->actingAs($this->owner)->get(self::AT.'?tab=held')->assertOk()->inertiaProps('rows');
        $this->assertNotSame([[], []], array_column($rows, 'claims'));
        $this->post(self::AT."/{$rows[0]['id']}/show")->assertSessionHasNoErrors();
        $this->enter();
        $this->assertSame('shown', Review::query()->whereKey($rows[0]['id'])->value('state'));
    }

    public function test_the_shop_answers_and_hides_for_a_reason_and_the_stars_stay(): void
    {
        $this->say($this->order(), ['stars' => '5', 'body' => 'Lovely']);
        $this->say($this->order(), ['stars' => '1', 'body' => 'You are thieves', 'photos' => [UploadedFile::fake()->image('b.jpg', 400, 400)]]);
        [$good, $bad] = Review::query()->orderBy('id')->pluck('id')->all();
        $this->actingAs($this->owner);
        $this->post(self::AT."/$good/answer", ['body' => "Thank you!\nCome again."])->assertSessionHasNoErrors();
        $this->post(self::AT."/$good/answer", ['body' => 'It cures diabetes'])->assertSessionHasErrors('body');
        $this->post(self::AT."/$bad/hide", [])->assertSessionHasErrors('reason');
        $this->post(self::AT."/$bad/hide", ['reason' => 'unhappy'])->assertSessionHasErrors('reason');
        $this->post(self::AT."/$bad/hide", ['reason' => 'insult'])->assertSessionHasNoErrors();
        $this->enter();
        $this->look('/product/'.$this->saree->product_id)->assertSee('Lovely')->assertSee('Come again.')->assertDontSee('thieves')->assertSee('3.0')->assertSee(__('shopfront.review.hidden', ['count' => 1]));
        $this->look("/review/$bad/0")->assertNotFound();
        $this->actingAs($this->owner)->get(self::AT."/$bad/photo/0")->assertOk();
        $this->assertSame([$bad], array_column($this->get(self::AT.'?tab=hidden')->inertiaProps('rows'), 'id'));
        $this->assertSame([], $this->get(self::AT)->inertiaProps('rows'));
        $this->enter();
        $this->assertSame(1, DB::table('audit_entries')->where('action', 'review.turned')->count());
    }

    public function test_one_that_came_back_later_says_so(): void
    {
        $order = $this->order();
        $this->say($order);
        app(MoveOrder::class)($order->id, OrderState::Returned, $order->refresh()->version, true);
        $this->look('/product/'.$this->saree->product_id)->assertSee(__('shopfront.review.returned'));
    }

    public function test_other_people_and_other_shops_stay_out(): void
    {
        $this->say($this->order());
        $id = Review::query()->sole()->id;
        $staff = $this->person('+8801712000002', 'Rafi');
        $this->seat($this->shop, $staff, Role::OrderStaff);
        $stranger = $this->person('+8801712000003', 'Other');
        $theirs = $this->shop($stranger, 'onno');
        app(Tenant::class)->run($theirs, fn () => $theirs->update(['status' => 'live']));
        $this->actingAs($staff)->get(self::AT)->assertForbidden();
        $this->actingAs($staff)->post(self::AT."/$id/hide", ['reason' => 'other'])->assertForbidden();
        $this->actingAs($stranger)->get(self::AT)->assertNotFound();
        $this->actingAs($stranger)->post("/s/onno/reviews/$id/hide", ['reason' => 'other'])->assertNotFound();
        $this->actingAs($stranger)->get("/s/onno/reviews/$id/photo/0")->assertNotFound();
        $this->get("http://onno.poshora.test/review/$id/0")->assertNotFound();
    }
}
