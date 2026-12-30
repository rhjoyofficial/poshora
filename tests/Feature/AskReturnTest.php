<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Actions\WriteOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\StaffOrder;
use App\Modules\Returns\Actions\AskReturn;
use App\Modules\Returns\Models\ReturnPhoto;
use App\Modules\Returns\Models\ReturnRequest;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Hosts;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class AskReturnTest extends TestCase
{
    private User $owner;

    private Shop $shop;

    private int $saree;

    private int $mug;

    /** Named in full, because a visit to the shop would otherwise send the next one there too. */
    private string $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private_photos');
        $this->admin = 'http://'.Hosts::admin();
        $this->owner = $this->person();
        $this->shop = $this->shop($this->owner);
        app(Tenant::class)->actAs($this->owner->id);
        app(Tenant::class)->enter($this->shop);
        [$this->saree, $this->mug] = array_map(function (string $name): int {
            $id = Variant::query()->create(['product_id' => Product::query()->create(['name' => $name, 'status' => 'live'])->id, 'price' => 40000])->id;
            app(StockBook::class)->move($id, Kind::Opening, 20);

            return $id;
        }, ['Saree', 'Mug']);
    }

    /** @param array<int, int> $goods */
    private function order(array $goods, OrderState $to = OrderState::Delivered): Order
    {
        $order = app(WriteOrder::class)->take(
            new StaffOrder(new Buyer('Nasrin Akter', '+8801712000009', 'House 4', 'dhaka'), Basket::of($goods), 8000, 0, 8000 + 40000 * array_sum($goods)),
            'hand', (string) Str::uuid(),
        );
        foreach ([OrderState::Confirmed, OrderState::Packed, OrderState::Sent, OrderState::Delivered, OrderState::Returned] as $step) {
            if ($order->state === $to) {
                break;
            }
            $order = app(MoveOrder::class)($order->id, $step, $order->version, true);
        }

        return $order->refresh();
    }

    /** @param array<string, mixed> $more
     * @return TestResponse<Response>
     */
    private function ask(Order $order, array $more = [], ?string $token = null): TestResponse
    {
        return $this->post('http://rongdhonu.poshora.test/o/'.($token ?? $order->token).'/return', [...['pieces' => [$this->saree => '1'], 'kind' => 'return', 'reason' => 'damaged', 'body' => 'Torn at the border'], ...$more]);
    }

    private function jpeg(int $width = 1600, int $height = 1000, string $hidden = ''): UploadedFile
    {
        ob_start();
        imagejpeg(imagecreatetruecolor(max(1, $width), max(1, $height)));
        $bytes = (string) ob_get_clean();
        if ($hidden !== '') {
            $bytes = substr($bytes, 0, 2)."\xFF\xFE".pack('n', strlen($hidden) + 2).$hidden.substr($bytes, 2);
        }

        return UploadedFile::fake()->createWithContent('a.jpg', $bytes);
    }

    private function back(): void
    {
        app(Tenant::class)->actAs($this->owner->id);
        app(Tenant::class)->enter($this->shop);
    }

    public function test_a_buyer_asks_and_the_shop_answers_once(): void
    {
        $order = $this->order([$this->saree => 1, $this->mug => 3]);
        $track = "http://rongdhonu.poshora.test/o/$order->token";
        $this->get($track)->assertOk()->assertSee(__('shopfront.ask.go'));
        $this->get("$track/return")->assertOk()->assertSee('enctype="multipart/form-data"', false)->assertHeader('Referrer-Policy', 'origin')->assertHeader('X-Frame-Options', 'DENY');

        $this->ask($order, ['pieces' => [$this->saree => '1', $this->mug => '২'], 'photos' => [$this->jpeg(hidden: 'home at 23.7,90.4')]])->assertRedirect("/o/$order->token#asked");
        $this->back();
        $asked = ReturnRequest::query()->sole();
        $this->assertEquals([$this->saree => 1, $this->mug => 2], $asked->pieces);
        $this->assertSame(['open', 'damaged', 'Torn at the border', null], [$asked->state, $asked->reason, $asked->words, $asked->answered_at]);
        $this->assertTrue($order->events()->where('kind', 'wants_return')->exists());

        // What we keep is a new file: no place, no hidden text.
        $photo = ReturnPhoto::query()->sole();
        $kept = (string) Storage::disk('private_photos')->get("$photo->name.webp");
        $this->assertStringNotContainsString('home at', $kept);
        $this->assertSame([1200, 750, IMAGETYPE_WEBP], array_slice((array) getimagesizefromstring($kept), 0, 3));

        $this->get($track)->assertOk()->assertSee(__('shopfront.ask.said.open'))->assertDontSee(__('shopfront.ask.go'))->assertDontSee($photo->name);
        $this->get("$track/return")->assertRedirect("/o/$order->token#asked");

        $here = "{$this->admin}/s/{$this->shop->slug}/orders/$order->id";
        $this->actingAs($this->owner)->get($here)->assertInertia(fn (AssertableInertia $page) => $page->where('asking', 1)->where('asked.0.state', 'open')->where('asked.0.photos', [$photo->id])
            ->where('asked.0.goods', [['name' => 'Saree', 'pieces' => 1], ['name' => 'Mug', 'pieces' => 2]])->etc());
        $this->get("{$this->admin}/s/{$this->shop->slug}/returns?tab=asked")->assertInertia(fn (AssertableInertia $page) => $page->where('tab', 'asked')->where('rows.0.id', $order->id)->where('rows.0.pieces', 3)->etc());
        $this->get("{$this->admin}/s/{$this->shop->slug}/returns/photo/$photo->id")->assertOk()->assertHeader('Content-Type', 'image/webp')->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->get("{$this->admin}/s/{$this->shop->slug}")->assertInertia(fn (AssertableInertia $page) => $page->where('work.asked', 1)->where('work.asked_since', $asked->created_at->toIso8601String())->etc());

        // A no needs a reason, a yes does not.
        $this->post("$here/return/$asked->id", ['yes' => false, 'answer' => ' '])->assertSessionHasErrors('answer');
        $this->post("$here/return/$asked->id", ['yes' => true, 'answer' => 'A rider comes on Sunday'])->assertSessionHasNoErrors();
        $this->post("$here/return/$asked->id", ['yes' => false, 'answer' => 'Changed my mind'])->assertSessionHasErrors('answer');
        $this->back();
        $this->assertSame(['yes', 'A rider comes on Sunday', 'Sabrina', $this->owner->id], array_values($asked->refresh()->only(['state', 'answer', 'by_name', 'user_id'])));
        $this->get($track)->assertSee(__('shopfront.ask.said.yes'))->assertSee('A rider comes on Sunday')->assertDontSee('Sabrina');
        $this->assertSame(OrderState::Delivered, $order->refresh()->state);
    }

    public function test_only_in_time_only_when_delivered_and_only_when_the_shop_allows(): void
    {
        foreach ([OrderState::New, OrderState::Sent, OrderState::Returned] as $state) {
            $order = $this->order([$this->saree => 1], $state);
            $this->get("http://rongdhonu.poshora.test/o/$order->token")->assertDontSee(__('shopfront.ask.go'));
            $this->ask($order)->assertRedirect("/o/$order->token#asked");
            $this->back();
            $this->assertSame(0, ReturnRequest::query()->count(), $state->value);
        }

        $order = $this->order([$this->saree => 1]);
        $day = $order->delivered_at?->copy()->setTimezone('Asia/Dhaka') ?? now();
        $front = ShopFront::mine();
        $this->travelTo($day->copy()->addDays(7)->setTime(23, 59));
        $this->assertTrue(AskReturn::may($order, $front));
        $this->travelTo($day->copy()->addDays(8)->setTime(0, 1));
        $this->assertFalse(AskReturn::may($order, $front));
        $this->travelBack();
        $front->update(['return_days' => 0]);
        $this->ask($order)->assertRedirect("/o/$order->token#asked");
        $this->back();
        $this->assertSame(0, ReturnRequest::query()->count());
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function wrong(): array
    {
        return [
            'nothing chosen' => [['pieces' => []], 'pieces'], 'pieces as text' => [['pieces' => 'all'], 'pieces'], 'more than bought' => [['pieces' => ['saree' => '2']], 'pieces'],
            'less than nothing' => [['pieces' => ['saree' => '-1']], 'pieces'], 'no wish' => [['kind' => 'refund'], 'kind'], 'no reason' => [['reason' => ['damaged']], 'reason'],
            'other without words' => [['reason' => 'other', 'body' => '  '], 'body'],
        ];
    }

    /** @param array<string, mixed> $more */
    #[DataProvider('wrong')]
    public function test_what_is_missing_is_said_and_what_was_typed_stays(array $more, string $where): void
    {
        $order = $this->order([$this->saree => 1]);
        if (is_array($more['pieces'] ?? null) && isset($more['pieces']['saree'])) {
            $more['pieces'] = [$this->saree => $more['pieces']['saree']];
        }
        $answer = $this->ask($order, $more)->assertStatus(422)->assertSee("id=\"$where-problem\"", false);
        if ($where !== 'body') {
            $answer->assertSee('Torn at the border');
        }
        $this->back();
        $this->assertSame(0, ReturnRequest::query()->count());
    }

    public function test_files_that_are_no_photos_leave_nothing_behind(): void
    {
        $order = $this->order([$this->saree => 1]);
        $giant = "\x89PNG\r\n\x1A\n".pack('N', 13).'IHDR'.pack('NN', 50000, 50000)."\x08\x02\0\0\0".pack('N', 0);
        foreach ([
            'script' => [$this->jpeg(), UploadedFile::fake()->createWithContent('a.jpg', '<?php system($_GET[0]);')],
            'svg' => [UploadedFile::fake()->createWithContent('a.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')],
            'giant' => [UploadedFile::fake()->createWithContent('a.png', $giant)],
            'four' => array_fill(0, 4, $this->jpeg(20, 20)),
            'too big to arrive' => [new UploadedFile(__FILE__, 'a.jpg', 'image/jpeg', UPLOAD_ERR_INI_SIZE, true)],
        ] as $what => $files) {
            $this->ask($order, ['photos' => $files])->assertStatus(422)->assertSee('id="photos-problem"', false);
            $this->back();
            $this->assertSame(0, ReturnRequest::query()->count(), $what);
            $this->assertSame([], Storage::disk('private_photos')->allFiles(), $what);
        }
        // Something that is no file at all is no reason to lose the request.
        $this->ask($order, ['photos' => 'x'])->assertRedirect();
    }

    public function test_another_order_or_shop_is_out_of_reach(): void
    {
        $order = $this->order([$this->saree => 1]);
        $this->ask($order, ['pieces' => [$this->mug => '1']])->assertStatus(422);
        $this->ask($order, token: str_repeat('a', 32))->assertNotFound();
        $this->post("http://rongdhonu.poshora.test/o/$order->token/return", [], ['Origin' => 'https://evil.example'])->assertForbidden();

        $this->ask($order, ['photos' => [$this->jpeg(40, 40)]])->assertRedirect();
        $this->back();
        $asked = ReturnRequest::query()->sole();
        $photo = ReturnPhoto::query()->sole();
        $second = $this->order([$this->mug => 1]);

        $stranger = $this->person('+8801712000002', 'Karim');
        $this->shop($stranger, 'other');
        $this->get('http://other.poshora.test/o/'.$order->token)->assertNotFound();
        $this->actingAs($stranger)->get("{$this->admin}/s/other/returns/photo/$photo->id")->assertNotFound();
        $this->get("{$this->admin}/s/{$this->shop->slug}/returns/photo/$photo->id")->assertNotFound();
        $this->post("{$this->admin}/s/other/orders/$order->id/return/$asked->id", ['yes' => true])->assertNotFound();
        // The right shop, the wrong order.
        $this->actingAs($this->owner)->post("{$this->admin}/s/{$this->shop->slug}/orders/$second->id/return/$asked->id", ['yes' => true])->assertNotFound();
    }

    public function test_who_packs_sees_neither_the_request_nor_its_photos(): void
    {
        $order = $this->order([$this->saree => 1]);
        $this->ask($order, ['photos' => [$this->jpeg(40, 40)]])->assertRedirect();
        $this->back();
        $asked = ReturnRequest::query()->sole();
        $photo = ReturnPhoto::query()->sole();
        $packer = $this->person('+8801712000003', 'Rafiq');
        $this->seat($this->shop, $packer, Role::Packer);
        $base = "{$this->admin}/s/{$this->shop->slug}";

        $this->actingAs($packer)->get("$base/returns/photo/$photo->id")->assertNotFound();
        // Who only reads orders sees what the buyer sent, but not the desk where returns are opened.
        $this->get("$base/returns?tab=asked")->assertInertia(fn (AssertableInertia $page) => $page->where('tab', 'wait')->where('asking', null)->etc());
        $this->get("$base")->assertInertia(fn (AssertableInertia $page) => $page->where('work.back', 0)->missing('work.asked')->etc());
        $this->get("$base/orders")->assertInertia(fn (AssertableInertia $page) => $page->where('asking', 0)->where('asked', [])->etc());
        $this->post("$base/orders/$order->id/return/$asked->id", ['yes' => true])->assertForbidden();
    }

    public function test_who_only_reads_orders_sees_what_the_buyer_sent(): void
    {
        $order = $this->order([$this->saree => 1]);
        $this->ask($order, ['photos' => [$this->jpeg(40, 40)]])->assertRedirect();
        $this->back();
        $photo = ReturnPhoto::query()->sole();
        $desk = $this->person('+8801712000003', 'Rafiq');
        $this->seat($this->shop, $desk, Role::OrderStaff)->adjustments()->create(['permission' => Permission::Packing, 'allowed' => false]);
        $base = "{$this->admin}/s/{$this->shop->slug}";
        $this->actingAs($desk)->get("$base/returns/photo/$photo->id")->assertOk();
        $this->get("$base/returns")->assertForbidden();
    }

    public function test_three_times_for_one_order_and_not_all_day_long(): void
    {
        $order = $this->order([$this->saree => 1]);
        for ($time = 1; $time <= 3; $time++) {
            $this->ask($order)->assertRedirect();
            $this->back();
            $this->assertSame($time, ReturnRequest::query()->count());
            ReturnRequest::query()->where('state', 'open')->sole()->update(['state' => 'no', 'answer' => 'Worn already']);
        }
        $this->ask($order)->assertRedirect("/o/$order->token#asked");
        $this->back();
        $this->assertSame(3, ReturnRequest::query()->count());

        $busy = $this->order([$this->saree => 1]);
        for ($try = 1; $try <= 20; $try++) {
            $this->ask($busy, ['kind' => ''])->assertStatus(422);
        }
        $this->ask($busy)->assertStatus(429);
    }

    public function test_two_at_one_moment_make_one_request(): void
    {
        $order = $this->order([$this->saree => 1]);
        $lock = Cache::lock("ask-return:$order->id:now", 60);
        $this->assertTrue((bool) $lock->get());
        $this->ask($order)->assertStatus(429);
        $lock->release();
        $this->back();
        $this->assertSame(0, ReturnRequest::query()->count());
        $this->ask($order)->assertRedirect();
        $this->ask($order)->assertRedirect("/o/$order->token#asked");
        $this->back();
        $this->assertSame(1, ReturnRequest::query()->count());
    }

    public function test_the_database_holds_the_same_rules(): void
    {
        $order = $this->order([$this->saree => 1]);
        $new = $this->order([$this->saree => 1], OrderState::New);
        $no = function (string $code, callable $try): void {
            try {
                DB::transaction(function () use ($try): void {
                    $try();
                });
                $this->fail("Expected $code");
            } catch (QueryException $e) {
                $this->assertSame($code, $e->getCode(), $e->getMessage());
            }
        };
        $make = fn (array $more = []) => ReturnRequest::query()->create([...['order_id' => $order->id, 'kind' => 'return', 'reason' => 'fit', 'pieces' => [$this->saree => 1]], ...$more]);

        $no('PS006', fn () => $make(['order_id' => $new->id]));
        foreach ([[], [$this->mug => 1], [$this->saree => 2], [$this->saree => 0], [$this->saree => 0.5], [$this->saree => '1'], [$this->saree => 1, 'x' => 1]] as $pieces) {
            $no('PS009', fn () => $make(['pieces' => $pieces]));
        }
        // An answer can not come along with the question.
        $asked = $make(['state' => 'yes', 'answer' => 'Sure'])->refresh();
        $this->assertSame(['open', null], [$asked->state, $asked->answer]);
        $no('23505', fn () => $make());
        $no('23514', fn () => $asked->update(['state' => 'no']));
        $asked->refresh()->update(['state' => 'no', 'answer' => 'Worn']);
        $no('PS006', fn () => $asked->refresh()->update(['state' => 'yes']));
        $no('42501', fn () => DB::table('return_requests')->update(['words' => 'x']));
        $no('42501', fn () => DB::table('return_requests')->delete());
        $no('42501', fn () => DB::table('return_photos')->delete());

        for ($at = 1; $at <= 3; $at++) {
            ReturnPhoto::query()->create(['order_id' => $order->id, 'request_id' => $asked->id, 'name' => "p$at"]);
        }
        $no('PS009', fn () => ReturnPhoto::query()->create(['order_id' => $order->id, 'request_id' => $asked->id, 'name' => 'p4']));
        $no('23503', fn () => ReturnPhoto::query()->create(['order_id' => $new->id, 'request_id' => $asked->id, 'name' => 'p5']));
    }

    public function test_who_opens_the_parcel_can_keep_photos_of_it(): void
    {
        $order = $this->order([$this->saree => 1], OrderState::Returned);
        $packer = $this->person('+8801712000003', 'Rafiq');
        $this->seat($this->shop, $packer, Role::Packer);
        $here = "{$this->admin}/s/{$this->shop->slug}/returns/$order->id";
        $found = [$this->saree => ['good' => 0, 'damaged' => 1, 'missing' => 0, 'wrong' => 0]];

        $this->actingAs($packer)->post($here, ['found' => $found, 'photos' => [UploadedFile::fake()->createWithContent('a.jpg', 'no photo')]])->assertSessionHasErrors('photos');
        $this->assertSame([], Storage::disk('private_photos')->allFiles());
        $this->post($here, ['found' => $found, 'photos' => [$this->jpeg(400, 300)]])->assertSessionHasNoErrors();
        // Sent twice: the second one leaves no file behind.
        $this->post($here, ['found' => $found, 'photos' => [$this->jpeg(400, 300)]])->assertSessionHasErrors('found');
        $this->assertCount(1, Storage::disk('private_photos')->allFiles());
        $this->back();
        $photo = ReturnPhoto::query()->sole();
        $this->assertNull($photo->request_id);
        $this->get($here)->assertInertia(fn (AssertableInertia $page) => $page->where('order.photos', [$photo->id])->etc());
        $this->get("{$this->admin}/s/{$this->shop->slug}/returns/photo/$photo->id")->assertOk();
    }

    public function test_the_seller_chooses_the_days(): void
    {
        $settings = fn () => $this->actingAs($this->owner)->get("{$this->admin}/s/{$this->shop->slug}/settings")->viewData('page')['props']['values'];
        foreach (['14' => 14, '৩' => 3, '' => 0] as $typed => $days) {
            $this->post("{$this->admin}/s/{$this->shop->slug}/settings", [...$settings(), 'return_days' => (string) $typed])->assertSessionHasNoErrors();
            $this->back();
            $this->assertSame($days, ShopFront::mine()->return_days);
        }
        foreach (['61', '-1', '2.5', 'week'] as $typed) {
            $this->post("{$this->admin}/s/{$this->shop->slug}/settings", [...$settings(), 'return_days' => $typed])->assertSessionHasErrors('return_days');
        }
    }
}
