<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Messages\Contracts\SmsSender;
use App\Modules\Messages\Enums\News;
use App\Modules\Messages\Jobs\SendText;
use App\Modules\Messages\Models\MessageText;
use App\Modules\Messages\Models\NoMessage;
use App\Modules\Messages\Models\SentMessage;
use App\Modules\Messages\SmsRefused;
use App\Modules\Messages\Wording;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Actions\WriteOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\StaffOrder;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Hosts;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Page;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** News about an order by SMS: right text, right person, once, and never against a "no". */
final class OrderMessagesTest extends TestCase
{
    private const AT = '/s/rongdhonu';

    private User $owner;

    private Shop $mine;

    private Variant $sari;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->owner = $this->person();
        $this->mine = $this->shop($this->owner);
        $this->inShop(function (): void {
            $this->mine->update(['status' => 'live']);
            ShopFront::mine()->update(['delivery_dhaka' => 7000, 'delivery_outside' => 13000, 'phone' => '+8801712000001', 'show_phone' => true]);
            $product = Product::query()->create(['name' => 'Sari', 'status' => 'live']);
            $this->sari = Variant::query()->create(['product_id' => $product->id, 'price' => 100000]);
            app(StockBook::class)->move($this->sari->id, Kind::Opening, 500);
        });
        $this->actingAs($this->owner);
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    private function inShop(\Closure $work): mixed
    {
        return app(Tenant::class)->run($this->mine, $work);
    }

    private function order(OrderState $state = OrderState::Confirmed, string $phone = '+8801819336200', string $name = 'Labonee'): Order
    {
        return $this->inShop(function () use ($state, $phone, $name): Order {
            $order = app(WriteOrder::class)->take(new StaffOrder(new Buyer($name, $phone, 'House 14, Road 3', 'dhaka'), Basket::of([$this->sari->id => 1]), null, 0, 107000), 'hand', (string) Str::uuid());
            foreach ([OrderState::Confirmed, OrderState::Packed, OrderState::Sent, OrderState::Delivered] as $to) {
                if ($order->state === $state) {
                    break;
                }
                $order = app(MoveOrder::class)($order->id, $to, $order->version, true);
            }

            return $order;
        });
    }

    /**
     * @param  list<int>  $orders
     * @return TestResponse<Response>
     */
    private function tell(string $news, array $orders): TestResponse
    {
        return $this->from(self::AT.'/sms')->post(config('app.url').self::AT.'/sms', ['news' => $news, 'orders' => $orders]);
    }

    /** Runs every message that waits, as the worker would. */
    private function work(): void
    {
        foreach (Queue::pushed(SendText::class) as $job) {
            $job->handle(app(Tenant::class), app(SmsSender::class));
        }
    }

    /** @return list<string> */
    private function states(): array
    {
        return $this->inShop(fn () => array_values(SentMessage::query()->orderBy('id')->pluck('state')->all()));
    }

    public function test_one_buyer_is_told_once(): void
    {
        $order = $this->order();
        $this->get(self::AT."/orders/$order->id")->assertInertia(fn (Page $page) => $page->where('sms.news', 'confirmed')->where('sms.parts', 1)->where('sms.why', null)->where('sms.last', null));

        $this->tell('confirmed', [$order->id])->assertSessionHasNoErrors()->assertSessionHas('note');
        Queue::assertPushedOn('messages', SendText::class);
        $this->work();
        $this->work();

        $this->assertCount(1, $this->sms->sent);
        $this->assertSame('+8801819336200', $this->sms->sent[0]['phone']);
        $this->assertStringContainsString("Rongdhonu: অর্ডার $order->number কনফার্ম। কুরিয়ার 1,070 টাকা নেবে।", $this->sms->sent[0]['text']);
        $this->assertSame(['sent'], $this->states());
        $this->get(self::AT."/orders/$order->id")->assertInertia(fn (Page $page) => $page->where('sms.last.state', 'sent')->where('order.events.0.kind', 'sms_confirmed'));

        // The second tap, also when it comes from another page.
        $this->tell('confirmed', [$order->id])->assertSessionHasErrors('sms');
        $this->assertSame(['sent'], $this->states());
    }

    public function test_each_text_says_what_is_true_now(): void
    {
        $order = $this->order(OrderState::Sent);
        $this->tell('confirmed', [$order->id])->assertSessionHasErrors('sms');
        $this->tell('sent', [$order->id])->assertSessionHasNoErrors();
        $this->work();
        $this->assertStringContainsString(Hosts::url('rongdhonu.'.config('poshora.shop_domain'), "/o/$order->token"), $this->sms->sent[0]['text']);

        // A text with the code of the parcel waits until there is one.
        $this->inShop(fn () => MessageText::query()->create(['news' => 'sent', 'text' => '{code}']));
        $second = $this->order(OrderState::Sent, '+8801819336201');
        $this->tell('sent', [$second->id])->assertSessionHasErrors(['sms' => __('messages.why.no_code')]);
    }

    public function test_a_stranger_cannot_use_the_name_to_send_a_link(): void
    {
        $this->inShop(fn () => MessageText::query()->create(['news' => 'confirmed', 'text' => '{name}: {number}']));
        foreach ([
            'Win at https://evil.example/x now' => 'Win at https evil. example',
            'Md.Rahim' => 'Md. Rahim', 'শিরিন সুলতানা' => 'শিরিন সুলতানা', '{link}' => 'link', 'Call 01711111111' => 'Call', '12345' => 'ক্রেতা',
        ] as $typed => $told) {
            [$text] = $this->inShop(fn () => Wording::fill('{name}', News::Confirmed, (new Order)->forceFill(['number' => 1, 'name' => $typed, 'token' => 'x', 'total' => 0, 'paid' => 0]), $this->mine, 0, null, null));
            $this->assertStringStartsWith($told, $text);
            $this->assertDoesNotMatchRegularExpression('~\S\.\S|://|\d~u', $text);
        }
    }

    public function test_nobody_is_written_to_after_a_no(): void
    {
        $order = $this->order();
        $token = $order->token;
        $home = Hosts::url('rongdhonu.'.config('poshora.shop_domain'), "/o/$token");

        // The "no" comes between the tap of the seller and the worker.
        $this->tell('confirmed', [$order->id])->assertSessionHasNoErrors();
        $this->get($home)->assertOk()->assertSee(__('shopfront.track.sms_stop', [], 'bn'));
        $this->post("$home/sms", ['sms' => 'off'])->assertRedirect("/o/$token#sms");
        $this->get($home)->assertSee(__('shopfront.track.sms_start', [], 'bn'));
        $this->work();
        $this->assertSame([], $this->sms->sent);
        $this->assertSame(['stopped'], $this->states());

        // It holds for every order of this phone, and the shop cannot take it back.
        $second = $this->order(OrderState::Sent);
        $this->tell('sent', [$second->id])->assertSessionHasErrors('sms');
        $this->get(self::AT.'/sms?news=sent')->assertInertia(fn (Page $page) => $page->has('rows', 0)->where('counts.sent', 0));
        $this->post(self::AT."/customers/$second->customer_id/sms", ['on' => true])->assertSessionHasErrors('on');
        $this->get(self::AT."/customers/$second->customer_id")->assertInertia(fn (Page $page) => $page->where('customer.no_sms', 'buyer'));

        // Pressed by mistake: it can be taken back at once. Later it stands (see OldMessagesTest).
        $this->post("$home/sms", ['sms' => 'on'])->assertRedirect();
        $this->tell('sent', [$second->id])->assertSessionHasNoErrors();
        $this->work();
        $this->assertCount(1, $this->sms->sent);
    }

    public function test_the_no_of_the_buyer_stands_above_that_of_the_shop(): void
    {
        $order = $this->order();
        $at = config('app.url').self::AT."/customers/$order->customer_id/sms";
        $home = Hosts::url('rongdhonu.'.config('poshora.shop_domain'), "/o/$order->token");
        $this->post($at, ['on' => false])->assertSessionHasNoErrors();
        // The page of the order cannot undo what the shop has switched off.
        $this->post("$home/sms", ['sms' => 'on'])->assertRedirect();
        $this->assertSame(['shop'], $this->inShop(fn () => NoMessage::query()->pluck('by')->all()));

        $this->post("$home/sms", ['sms' => 'off'])->assertRedirect();
        $this->assertSame(['buyer'], $this->inShop(fn () => NoMessage::query()->pluck('by')->all()));
        $this->post($at, ['on' => false])->assertSessionHasNoErrors();
        $this->post($at, ['on' => true])->assertSessionHasErrors('on');
        $this->assertSame(['buyer'], $this->inShop(fn () => NoMessage::query()->pluck('by')->all()));
    }

    public function test_no_link_but_ours_comes_out_of_the_parts(): void
    {
        $order = $this->order(name: 'com');
        $fill = fn (string $text, string $shop = 'Rongdhonu') => $this->inShop(fn () => Wording::fill($text, News::Confirmed, $order, (new Shop)->forceFill(['name' => $shop, 'slug' => 'rongdhonu']), 0, null, null));

        foreach (['win.{name}', 'http://{number}', 'bit.{name}/x', '10.0.0.{number}', 'দোকান.বাংলা'] as $text) {
            $this->assertSame('link', $fill($text)[1], $text);
        }
        $this->assertSame('link', Wording::wrong(News::Confirmed, 'দেখুন 192.168.10.12'));
        $this->assertSame(['Daraz. com. bd: 1', null], $fill('{shop}: 1', 'Daraz.com.bd'));
        $this->assertNull($fill('{shop}: {number}, {amount}. {link}')[1]);

        $this->inShop(fn () => MessageText::query()->create(['news' => 'confirmed', 'text' => 'win.{name}']));
        $this->tell('confirmed', [$order->id])->assertSessionHasErrors(['sms' => __('messages.why.link')]);
    }

    public function test_the_example_shows_no_order_to_those_who_may_not_see_orders(): void
    {
        $order = $this->order(name: 'Labonee Akter');
        $this->inShop(fn () => MessageText::query()->create(['news' => 'confirmed', 'text' => '{name}, {link}']));
        $page = $this->get(self::AT.'/sms/texts')->assertOk();
        $page->assertInertia(fn (Page $page) => $page->where('tries.confirmed.text', fn (string $text) => str_contains($text, 'Labonee')));
        $this->assertStringNotContainsString($order->token, (string) $page->getContent());

        $helper = $this->person('+8801712000044', 'Helper');
        $this->inShop(fn () => Member::query()->create(['user_id' => $helper->id, 'phone' => $helper->phone, 'name' => 'Helper', 'role' => Role::Packer, 'status' => 'active'])
            ->adjustments()->create(['permission' => Permission::Settings, 'allowed' => true]));
        $this->actingAs($helper)->get(self::AT.'/sms/texts')->assertOk()
            ->assertInertia(fn (Page $page) => $page->where('tries.confirmed.text', __('messages.sample_name', [], 'bn').', '.Hosts::url('rongdhonu.'.config('poshora.shop_domain'), '/o/'.str_repeat('8', 32))));
    }

    public function test_the_shop_can_switch_one_buyer_off_and_on(): void
    {
        $order = $this->order();
        $at = self::AT."/customers/$order->customer_id/sms";
        $this->post($at, ['on' => false])->assertSessionHasNoErrors();
        $this->post($at, ['on' => false])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->inShop(fn () => NoMessage::query()->where('by', 'shop')->count()));
        $this->tell('confirmed', [$order->id])->assertSessionHasErrors('sms');
        $this->post($at, ['on' => true])->assertSessionHasNoErrors();
        $this->tell('confirmed', [$order->id])->assertSessionHasNoErrors();
    }

    public function test_an_order_that_moved_on_gets_no_old_news(): void
    {
        $order = $this->order();
        $this->tell('confirmed', [$order->id]);
        $this->inShop(fn () => app(MoveOrder::class)($order->id, OrderState::Cancelled, $order->version));
        $this->work();
        $this->assertSame([], $this->sms->sent);
    }

    public function test_many_at_once_and_the_limit_of_the_day(): void
    {
        config(['poshora.sms_limits.shop' => 3]);
        $orders = array_map(fn (int $i) => $this->order(OrderState::Confirmed, "+88018193362$i"), range(10, 14));
        $this->get(self::AT.'/sms')->assertInertia(fn (Page $page) => $page->component('messages/send')->has('rows', 5)->where('counts.confirmed', 5)->where('left', 3)->where('rows.0.parts', 1));

        $this->tell('confirmed', array_map(fn (Order $order) => $order->id, $orders))->assertSessionHasNoErrors();
        $this->assertCount(2, session('not_sent'));
        $this->assertSame(__('messages.why.limit'), session('not_sent')[0]['why']);
        $this->work();
        $this->assertCount(3, $this->sms->sent);
        $this->get(self::AT.'/sms')->assertInertia(fn (Page $page) => $page->has('rows', 2)->where('left', 0));

        $this->tell('confirmed', range(1, 51))->assertSessionHasErrors('orders');
        $this->tell('confirmed', [$orders[4]->id, $orders[4]->id])->assertSessionHasErrors();
        $this->tell('birthday', [$orders[4]->id])->assertSessionHasErrors('news');
    }

    public function test_a_sender_that_fails_says_so_and_can_be_tried_again(): void
    {
        $order = $this->order();
        $this->tell('confirmed', [$order->id]);
        $log = Log::spy();
        $this->app->instance(SmsSender::class, new class implements SmsSender
        {
            public function send(string $phone, string $text): void
            {
                throw new SmsRefused("No route to $phone: $text");
            }
        });
        $this->work();
        $this->assertSame(['failed'], $this->states());
        $log->shouldHaveReceived('error')->once()->withArgs(fn (string $text, array $more) => ! str_contains($text.json_encode($more), '1819336200'));
        $this->get(self::AT.'/sms')->assertInertia(fn (Page $page) => $page->where('rows.0.failed', 'failed')->where('left', (int) config('poshora.sms_limits.shop')));

        $this->app->instance(SmsSender::class, $this->sms);
        Queue::fake();
        $this->tell('confirmed', [$order->id])->assertSessionHasNoErrors();
        $this->work();
        $this->assertSame(['failed', 'sent'], $this->states());
    }

    public function test_a_silent_sender_may_have_sent_it_and_that_counts_for_the_day(): void
    {
        config(['poshora.sms_limits.shop' => 3]);
        $order = $this->order();
        $this->app->instance(SmsSender::class, new class implements SmsSender
        {
            public function send(string $phone, string $text): void
            {
                throw new RuntimeException('timed out');
            }
        });
        for ($i = 0; $i < 3; $i++) {
            Queue::fake();
            $this->tell('confirmed', [$order->id])->assertSessionHasNoErrors();
            $this->work();
        }
        $this->assertSame(['unsure', 'unsure', 'unsure'], $this->states());
        $this->tell('confirmed', [$order->id])->assertSessionHasErrors(['sms' => __('messages.why.limit')]);
        $this->get(self::AT.'/sms')->assertInertia(fn (Page $page) => $page->where('rows.0.failed', 'unsure')->where('left', 0));

        // A clear no after it does not undo that the first may have arrived.
        config(['poshora.sms_limits.shop' => 4]);
        $this->app->instance(SmsSender::class, new class implements SmsSender
        {
            public function send(string $phone, string $text): void
            {
                throw new SmsRefused('No route');
            }
        });
        Queue::fake();
        $this->tell('confirmed', [$order->id])->assertSessionHasNoErrors();
        $this->work();
        $this->assertSame(['unsure', 'unsure', 'unsure', 'failed'], $this->states());
        $this->get(self::AT.'/sms')->assertInertia(fn (Page $page) => $page->where('rows.0.failed', 'unsure'));
        $this->get(self::AT."/orders/$order->id")->assertInertia(fn (Page $page) => $page->where('sms.last.state', 'unsure'));
    }

    public function test_asking_for_the_charge(): void
    {
        $this->inShop(function (): void {
            ShopFront::mine()->update(['advance_on' => true, 'advance_under' => 100, 'advance_after' => 1]);
        });
        $old = $this->order(OrderState::Sent);
        $this->inShop(fn () => app(MoveOrder::class)($old->id, OrderState::Returned, $old->version));
        $order = $this->order(OrderState::New);

        $this->get(self::AT."/orders/$order->id")->assertInertia(fn (Page $page) => $page->where('sms.news', 'ask'));
        $this->tell('ask', [$order->id])->assertSessionHasNoErrors();
        $this->work();
        $this->assertStringContainsString('70 টাকা', $this->sms->sent[0]['text']);
        $this->assertStringContainsString('01712000001', $this->sms->sent[0]['text']);
        $this->assertSame(7000, $this->inShop(fn () => Order::query()->findOrFail($order->id)->asked_advance));

        // Without a number to call the buyer could do nothing with it.
        $this->inShop(fn () => ShopFront::mine()->update(['show_phone' => false]));
        $next = $this->order(OrderState::New);
        $this->tell('ask', [$next->id])->assertSessionHasErrors(['sms' => __('messages.why.no_phone')]);
    }

    public function test_the_owner_writes_the_texts(): void
    {
        $page = $this->get(self::AT.'/sms/texts')->assertOk()->assertInertia(fn (Page $page) => $page->component('messages/texts')->where('tries.confirmed.parts', 1)->where('silent', 0));
        $seen = $page->inertiaProps('seen');
        $words = $page->inertiaProps('words');
        $auto = $page->inertiaProps('auto');
        $save = fn (array $change, ?string $sign = null) => $this->from(self::AT.'/sms/texts')->post(self::AT.'/sms/texts', ['words' => [...$words, ...$change], 'auto' => $auto, 'seen' => $sign ?? $seen]);

        // Something else than the form sends.
        $this->from(self::AT.'/sms/texts')->post(self::AT.'/sms/texts/try', ['words' => ['x']])->assertSuccessful();

        foreach (['Go to evil.com', 'http://x', 'www.x', 'See bit.ly/abc', "bit\u{200B}.ly/x", "bit.\u{2060}ly/x", "w\u{FE0F}ww.x", 'президент.рф/x', 'i❤.ws/x', 'evil。com', '例え.テスト', "bit\u{2024}ly/x", "bit\u{FE52}ly/x", "bit.\u{E0100}ly/x", "bit.\u{180B}ly/x", "bit.\u{17B5}ly/x", "bit.\u{2800}ly/x", 'দোকান.বাংলা', 'বই.ভারত/x', 'বই.দোকান/x', 'দোকান.ভাৰত', 'বই.দোকান?x', 'বই.দোকান#x'] as $bad) {
            $save(['confirmed' => $bad])->assertSessionHasErrors('words.confirmed');
        }
        foreach (['{password}', '{code}', '{shop', 'x}', '{ shop }'] as $bad) {
            $save(['confirmed' => $bad])->assertSessionHasErrors('words.confirmed');
        }
        $save(['confirmed' => str_repeat('a', 301)])->assertSessionHasErrors('words.confirmed');
        $save(['confirmed' => ['x']])->assertSessionHasErrors('words.confirmed');

        $save(['confirmed' => 'Order {number} from {shop} is confirmed. Total Tk. 500.50. বি.দ্র. টি.এস.সি, ঢা.বি. মো.রহিম। Md. Rahim'])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->inShop(fn () => MessageText::query()->count()));
        // Somebody else had the page open all along.
        $save(['confirmed' => 'Mine'])->assertSessionHasErrors('seen');

        $fresh = $this->get(self::AT.'/sms/texts')->inertiaProps('seen');
        $save(['confirmed' => ''], $fresh)->assertSessionHasNoErrors();
        $this->assertSame(0, $this->inShop(fn () => MessageText::query()->count()));

        $this->postJson(self::AT.'/sms/texts/try', ['words' => [...$words, 'confirmed' => str_repeat('ক', 71)]])->assertOk()->assertJsonPath('tries.confirmed.parts', 2)->assertJsonPath('tries.confirmed.signs', 71);
        $this->postJson(self::AT.'/sms/texts/try', ['words' => [...$words, 'confirmed' => '{x}']])->assertOk()->assertJsonPath('tries.confirmed.why', fn (?string $why) => $why !== null);
    }

    public function test_who_may_send_and_who_may_write(): void
    {
        $order = $this->order();
        foreach ([[Role::OrderStaff, 200, 403], [Role::Packer, 403, 403], [Role::Accounts, 403, 403], [Role::Manager, 200, 200]] as $i => [$role, $send, $write]) {
            $person = $this->person("+880171200001$i");
            $this->seat($this->mine, $person, $role);
            $this->actingAs($person);
            $this->get(self::AT.'/sms')->assertStatus($send);
            $this->get(self::AT.'/sms/texts')->assertStatus($write);
            if ($send === 403) {
                $this->tell('confirmed', [$order->id])->assertForbidden();
            }
            if ($role === Role::Packer) {
                $this->get(self::AT."/orders/$order->id")->assertOk()->assertInertia(fn (Page $page) => $page->where('sms', null));
            }
        }
        $this->assertSame([], $this->states());
    }

    public function test_another_shops_order_is_not_written_to(): void
    {
        $order = $this->order();
        $other = $this->shop($this->person('+8801712000099', 'Karim'), 'karim-store');
        $this->actingAs(User::query()->where('phone', '+8801712000099')->firstOrFail());
        $this->from('/s/karim-store/sms')->post('/s/karim-store/sms', ['news' => 'confirmed', 'orders' => [$order->id]])->assertSessionHasErrors('sms');
        $this->assertSame([], $this->states());

        $this->expectException(QueryException::class);
        app(Tenant::class)->run($other, fn () => SentMessage::query()->create(['order_id' => $order->id, 'news' => 'confirmed', 'text' => 'x', 'parts' => 1]));
    }
}
