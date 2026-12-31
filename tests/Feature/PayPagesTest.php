<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Buying\Actions\Buy;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Couriers\Actions\StartParcel;
use App\Modules\Couriers\Models\CourierAccount;
use App\Modules\Couriers\ParcelRefused;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Actions\WriteOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\StaffOrder;
use App\Modules\Payments\Actions\GiveBack;
use App\Modules\Payments\Actions\SavePayAccount;
use App\Modules\Payments\Actions\SettleTry;
use App\Modules\Payments\Contracts\PayDoor;
use App\Modules\Payments\Http\PayBox;
use App\Modules\Payments\Jobs\AskTry;
use App\Modules\Payments\Models\PayAccount;
use App\Modules\Payments\Models\PayBack;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Payments\Outside\PracticePay;
use App\Modules\Profit\ByCampaign;
use App\Modules\Profit\ByProduct;
use App\Modules\Profit\Khata;
use App\Modules\Profit\Models\OrderCost;
use App\Modules\Profit\Period;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Day;
use App\Support\Tenancy\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Page;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** What the buyer and the seller see of a payment, and who may do what. */
final class PayPagesTest extends TestCase
{
    private const SHOP = 'http://rongdhonu.poshora.test';

    private const KEYS = ['username' => 'shop', 'password' => 'secret', 'app_key' => 'app-1234', 'app_secret' => 'more'];

    private User $owner;

    private Shop $shop;

    private Variant $saree;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->owner = $this->person();
        $this->shop = $this->shop($this->owner);
        $this->enter();
        $this->shop->update(['status' => 'live']);
        $this->saree = Variant::query()->create(['product_id' => Product::query()->create(['name' => 'Red saree', 'status' => 'live'])->id, 'price' => 50000]);
        app(Buy::class)(['day' => Day::first(now()), 'supplier_id' => null, 'transport' => 0, 'paid' => 1500000, 'how' => 'cash', 'bill' => null, 'note' => null], [$this->saree->id => ['quantity' => 50, 'amount' => 1500000]], (string) Str::uuid());
        app(SavePayAccount::class)->keys(self::KEYS);
    }

    private function enter(): void
    {
        app('url')->setRequest(Request::create((string) config('app.url')));
        app(Tenant::class)->actAs($this->owner->id);
        app(Tenant::class)->enter($this->shop);
    }

    private function order(): Order
    {
        // @phpstan-ignore argument.type (the page of the shop has its own way in)
        return app(WriteOrder::class)->take(new StaffOrder(new Buyer('Labonee', '+8801819336200', 'House 14', 'dhaka'), Basket::of([$this->saree->id => 2]), 7000, 0, 107000), 'shop', (string) Str::uuid())->refresh();
    }

    /** @return TestResponse<Response> */
    private function look(Order $order, string $more = ''): TestResponse
    {
        $page = $this->get(self::SHOP."/o/$order->token$more", ['Cookie' => 'lang=en']);
        $this->enter();

        return $page;
    }

    /** Presses the button, and what is said on the page of the payment company. */
    private function pay(Order $order, string $end, string $what = 'all', int $amount = 107000): ?PayTry
    {
        $link = (string) $this->post(self::SHOP."/o/$order->token/pay", ['once' => (string) Str::uuid(), 'what' => $what, 'amount' => $amount])->assertStatus(303)->headers->get('Location');
        $this->assertStringStartsWith(self::SHOP.'/practice-pay/', $link);
        $this->get($link)->assertOk()->assertSee('practice-pay');
        $back = (string) $this->post($link, ['end' => $end])->assertStatus(303)->headers->get('Location');
        $this->assertStringStartsWith(self::SHOP.'/pay/P', $back);
        $this->assertStringNotContainsString($order->token, $back);
        $this->get($back)->assertRedirect(self::SHOP."/o/$order->token#pay");
        $this->enter();

        return PayTry::query()->where('order_id', $order->id)->orderByDesc('id')->first();
    }

    /** @param array<string, mixed> $what
     * @return TestResponse<Response> */
    private function press(User $who, string $way, array $what = [], bool $fresh = true): TestResponse
    {
        $answer = $this->actingAs($who)->withSession($fresh ? ['proved_at' => now()->getTimestamp()] : ['proved_at' => null])->from('/s/rongdhonu/orders')->post("/s/rongdhonu$way", $what);
        $this->enter();

        return $answer;
    }

    public function test_the_buyer_pays_all_of_it(): void
    {
        $order = $this->order();
        $page = $this->look($order)->assertOk()->assertSee(__('shopfront.bkash.go', locale: 'bn'))->assertDontSee(__('shopfront.bkash.go_asked', locale: 'bn'));
        $this->assertStringContainsString("form-action 'self' https://*.bkash.com", (string) $page->headers->get('Content-Security-Policy'));
        $try = $this->pay($order, 'paid');
        $this->assertSame(['paid', 107000], [$try?->state, $order->refresh()->paid]);
        $this->look($order)->assertSee(__('shopfront.bkash.said.paid', ['amount' => '1,070'], 'bn')[0])->assertDontSee("/o/$order->token/pay", false);
        // The address of the way back, opened again or by somebody else.
        $this->get(self::SHOP."/pay/$try?->invoice?status=failure")->assertRedirect(self::SHOP."/o/$order->token#pay");
        $this->enter();
        $this->assertSame(107000, $order->refresh()->paid);
    }

    public function test_the_buyer_pays_the_advance_that_was_asked_for(): void
    {
        $order = $this->order();
        $order->update(['asked_advance' => 20000]);
        $this->look($order)->assertSee(__('shopfront.bkash.go_asked', locale: 'bn'))->assertSee(__('shopfront.bkash.asked', ['amount' => '200'], 'bn'));
        $this->pay($order, 'paid', 'asked', 20000);
        $this->assertSame([20000, 87000], [$order->refresh()->paid, $order->toCollect()]);
        $this->look($order)->assertDontSee(__('shopfront.bkash.go_asked', locale: 'bn'))->assertSee('870');
    }

    public function test_every_other_end_is_said_in_plain_words(): void
    {
        foreach (['broke' => ['failed', 'refused'], 'leave' => ['made', 'left'], 'late' => ['unsure', 'asking'], 'lost' => ['unsure', 'asking']] as $end => [$state, $said]) {
            $order = $this->order();
            $try = $this->pay($order, $end);
            $this->assertSame([$state, 0], [$try?->state, $order->refresh()->paid], $end);
            $page = $this->look($order)->assertSee(__("shopfront.bkash.said.$said", ['amount' => '1,070'], 'bn')[0]);
            if ($said === 'asking') {
                // Neither a second payment nor a sum for the rider, while nobody knows.
                $page->assertDontSee("/o/$order->token/pay", false)->assertDontSee(__('shopfront.track.pay', locale: 'bn'));
            } else {
                $page->assertSee("/o/$order->token/pay", false)->assertSee(__('shopfront.track.pay', locale: 'bn'));
            }
        }
        $late = PayTry::query()->where('state', 'unsure')->orderBy('id')->firstOrFail();
        (new AskTry($this->shop->id, $late->id))->handle(app(Tenant::class), app(PayDoor::class), app(SettleTry::class));
        $this->enter();
        $this->assertSame(['paid', 107000, 1605], [$late->refresh()->state, $late->order?->refresh()->paid, $late->fee]);
    }

    public function test_what_does_not_fit_the_page_is_not_begun(): void
    {
        $order = $this->order();
        $once = (string) Str::uuid();
        foreach ([['amount' => 100], ['what' => 'asked'], ['what' => 'x'], ['once' => 'x'], ['amount' => [1]]] as $wrong) {
            $this->post(self::SHOP."/o/$order->token/pay", $wrong + ['once' => $once, 'what' => 'all', 'amount' => 107000])->assertRedirect(self::SHOP."/o/$order->token?pay=changed#pay");
        }
        $this->post(self::SHOP."/o/$order->token/pay", ['once' => $once, 'what' => 'all', 'amount' => 107000], ['Origin' => 'https://evil.test'])->assertForbidden();
        $this->post(self::SHOP.'/o/'.str_repeat('0', 32).'/pay', ['once' => $once])->assertNotFound();
        $this->get(self::SHOP.'/pay/P'.str_repeat('A', 24))->assertNotFound();
        $this->enter();
        $this->assertSame(0, PayTry::query()->count());
        $this->look($order, '?pay=changed')->assertSee(__('shopfront.bkash.said.changed', locale: 'bn')[0]);
        $this->look($order, '?pay=<b>')->assertOk()->assertDontSee('<b>', false);

        // The name of a payment opens nothing in another shop, and another payment of theirs in our address does nothing.
        $link = (string) $this->post(self::SHOP."/o/$order->token/pay", ['once' => $once, 'what' => 'all', 'amount' => 107000])->headers->get('Location');
        $this->enter();
        $try = PayTry::query()->sole();
        $other = $this->shop($this->person('+8801712000002', 'Karim'), 'karim-store');
        app(Tenant::class)->run($other, fn () => $other->update(['status' => 'live']));
        $this->post($link, ['end' => 'paid']);
        $this->get("http://karim-store.poshora.test/pay/$try->invoice?paymentID=$try->payment_id&status=success")->assertNotFound();
        $this->get(self::SHOP."/pay/$try->invoice?paymentID=OTHER&status=success");
        $this->enter();
        $this->assertSame('made', $try->refresh()->state);

        PayAccount::query()->update(['state' => 'refused']);
        $this->look($order)->assertDontSee("/o/$order->token/pay", false);
        config(['poshora.pay.driver' => 'real']);
        $this->get($link)->assertNotFound();
        $this->post($link, ['end' => 'paid'])->assertNotFound();
    }

    public function test_only_the_owner_with_a_fresh_proof_touches_the_keys(): void
    {
        $manager = $this->person('+8801712000003', 'Mina');
        $this->seat($this->shop, $manager, Role::Manager);
        $this->actingAs($manager)->get('/s/rongdhonu/pay')->assertForbidden();
        $this->actingAs($manager)->get('/s/rongdhonu/pay/keys')->assertForbidden();
        $this->actingAs($this->owner)->get('/s/rongdhonu/pay')->assertOk()->assertInertia(fn (Page $page) => $page->component('payments/account')->where('account', ['end' => '1234', 'ready' => true]));
        $this->get('/s/rongdhonu/pay/keys')->assertRedirect('/me/security');
        $this->enter();
        $this->withKey($this->owner);
        $this->press($this->owner, '/pay/keys', ['keys' => self::KEYS], fresh: false)->assertRedirect('/prove');
        $this->withSession(['proved_at' => now()->getTimestamp()])->get('/s/rongdhonu/pay/keys')->assertOk()->assertInertia(fn (Page $page) => $page->component('payments/keys'));
        $this->press($this->owner, '/pay/keys', ['keys' => ['password' => 'wrong', 'app_key' => 'app-9999'] + self::KEYS])->assertSessionHasErrors(['keys.username' => __('payments.failed.keys')]);
        $this->assertStringNotContainsString('app-9999', (string) json_encode(session()->all()));
        $this->press($this->owner, '/pay/keys', ['keys' => ['app_key' => 'app-9999'] + self::KEYS])->assertRedirect('/s/rongdhonu/pay')->assertSessionHasNoErrors();
        $this->assertSame('9999', PayAccount::current()->sole()->key_end);
        $this->withSession(['proved_at' => now()->getTimestamp()])->delete('/s/rongdhonu/pay/keys')->assertRedirect('/s/rongdhonu/pay');
        $this->enter();
        $this->assertSame(0, PayAccount::current()->count());
    }

    public function test_the_seller_sees_it_and_gives_it_back(): void
    {
        $order = $this->order();
        $try = $this->pay($order, 'paid') ?? $this->fail();
        $at = "/orders/$order->id/payments/$try->id";
        $manager = $this->person('+8801712000003', 'Mina');
        $this->seat($this->shop, $manager, Role::Manager);
        $this->withKey($this->owner);
        $this->withKey($manager);
        $this->actingAs($manager)->get("/s/rongdhonu/orders/$order->id")->assertInertia(fn (Page $page) => $page->where('order.tries.0.state', 'paid')->where('order.tries.0.may_back', 0));
        $this->enter();
        $give = fn (string $amount) => ['amount' => $amount, 'key' => (string) Str::uuid()];
        $this->press($manager, "$at/back", $give('100'))->assertForbidden();
        $this->press($this->owner, "$at/back", $give('100'), fresh: false)->assertRedirect('/prove');
        $this->assertSame(0, PayBack::query()->count());
        $this->press($this->owner, "$at/back", $give('0'))->assertSessionHasErrors('amount');
        $this->press($this->owner, "$at/back", $give('1071'))->assertSessionHasErrors(['amount' => __('payments.refused.more')]);
        $this->press($this->owner, '/orders/'.$this->order()->id."/payments/$try->id/back", $give('100'))->assertNotFound();
        $this->press($this->owner, "$at/back", $give('200'))->assertRedirect('/s/rongdhonu/orders')->assertSessionHasNoErrors();
        $this->assertSame(87000, $order->refresh()->paid);
        $this->actingAs($this->owner)->get("/s/rongdhonu/orders/$order->id")->assertInertia(fn (Page $page) => $page->where('order.payments', [])->where('order.tries.0.may_back', 87000)->where('order.tries.0.backs.0.state', 'done'));
    }

    public function test_what_no_machine_can_finish_waits_for_a_person(): void
    {
        $this->withKey($this->owner);
        $order = $this->order();
        $link = (string) $this->post(self::SHOP."/o/$order->token/pay", ['once' => (string) Str::uuid(), 'what' => 'all', 'amount' => 107000])->headers->get('Location');
        $this->enter();
        $try = PayTry::query()->sole();
        // Cancelled in the very moment in which bKash took the money.
        $try->update(['state' => 'paying', 'tried_at' => now()]);
        app(MoveOrder::class)($order->id, OrderState::Cancelled, $order->version);
        $this->post($link, ['end' => 'paid']);
        $this->enter();
        (new AskTry($this->shop->id, $try->id))->handle(app(Tenant::class), app(PayDoor::class), app(SettleTry::class));
        $this->enter();
        $this->assertSame(['paid', 'no_place'], [$try->refresh()->state, $try->reason]);
        $this->look($order)->assertSee(__('shopfront.bkash.said.no_place', ['amount' => '1,070'], 'bn')[0]);

        $this->actingAs($this->owner)->get('/s/rongdhonu')->assertInertia(fn (Page $page) => $page->where('work.money', 1));
        $this->get('/s/rongdhonu/orders/payments')->assertOk()->assertInertia(fn (Page $page) => $page->component('payments/look')->where('rows.0.why', 'no_place')->where('rows.0.order', $order->id));
        $this->enter();
        $at = "/orders/$order->id/payments/$try->id";
        $this->press($this->owner, "$at/place")->assertSessionHasErrors(['payment' => __('payments.still_no_place')]);
        app(MoveOrder::class)($order->id, OrderState::New, $order->refresh()->version);
        // Opened again, it is not asked to be paid a second time, and no rider is sent to collect it.
        $this->look($order)->assertDontSee("/o/$order->token/pay", false);
        app(MoveOrder::class)($order->id, OrderState::Confirmed, $order->refresh()->version);
        $courier = CourierAccount::query()->create(['courier' => 'steadfast', 'keys' => ['api_key' => 'x', 'secret_key' => 'y'], 'key_end' => 'x', 'state' => 'ready', 'door' => 'd', 'door_hash' => hash('sha256', 'd'), 'door_secret' => 's'])->refresh();
        try {
            app(StartParcel::class)($order->id, $order->refresh()->version, $courier);
            $this->fail('The parcel should wait.');
        } catch (ParcelRefused $e) {
            $this->assertSame('paying', $e->reason);
        }
        $this->press($this->owner, "$at/place")->assertSessionHasNoErrors()->assertRedirect('/s/rongdhonu/orders');
        $this->assertSame([107000, 0], [$order->refresh()->paid, PayTry::forAPerson()->count()]);

        // Nobody could say for a day whether it was paid.
        $second = $this->order();
        $silent = $this->pay($second, 'lost') ?? $this->fail();
        $never = "/orders/$second->id/payments/$silent->id/never";
        $this->press($this->owner, $never)->assertSessionHasErrors(['payment' => __('payments.moved_on')]);
        $silent->update(['next_ask_at' => null, 'reason' => 'silent']);
        $this->assertSame(1, PayTry::forAPerson()->count());
        $this->press($this->owner, $never, fresh: false)->assertRedirect('/prove');
        $this->press($this->owner, $never)->assertSessionHasNoErrors()->assertRedirect('/s/rongdhonu/orders');
        $this->assertSame(['failed', 'person'], [$silent->refresh()->state, $silent->reason]);
        $this->look($second)->assertSee("/o/$second->token/pay", false);
    }

    public function test_a_person_asks_bkash_again_from_the_page(): void
    {
        $this->withKey($this->owner);
        $order = $this->order();
        $try = $this->pay($order, 'lost') ?? $this->fail();
        $at = "/orders/$order->id/payments/$try->id";
        $this->press($this->owner, "$at/again")->assertSessionHasErrors(['payment' => __('payments.moved_on')]);
        $try->update(['next_ask_at' => null, 'reason' => 'silent']);
        // Now they know of it.
        PracticePay::put((string) $try->payment_id, ['end' => 'paid'] + (PracticePay::kept((string) $try->payment_id) ?? $this->fail()));
        $this->press($this->person('+8801712000099', 'Stranger'), "$at/again")->assertNotFound();
        $this->press($this->owner, "$at/again")->assertSessionHasNoErrors()->assertRedirect('/s/rongdhonu/orders');
        $this->assertSame(['paid', 107000], [$try->refresh()->state, $order->refresh()->paid]);

        // All of it went back. The page of the buyer says so and shows no payment that is not there.
        $this->look($order)->assertSee(__('shopfront.bkash.said.paid', ['amount' => '1,070'], 'bn')[0]);
        $this->press($this->owner, "$at/back", ['amount' => '1070', 'key' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->look($order)->assertSee(__('shopfront.bkash.said.back', ['amount' => '1,070'], 'bn')[0]);
        $this->press($this->owner, "$at/backs/".PayBack::query()->sole()->id.'/again')->assertSessionHasErrors('payment');
    }

    public function test_what_bkash_cannot_give_back_is_settled_by_the_owner(): void
    {
        $this->withKey($this->owner);
        $order = $this->order();
        $try = $this->pay($order, 'late') ?? $this->fail();
        app(MoveOrder::class)($order->id, OrderState::Cancelled, $order->refresh()->version);
        $try->update(['state' => 'paid', 'trx_id' => 'LESS1', 'paid_at' => now(), 'next_ask_at' => null, 'may_go_back' => 97000, 'reason' => 'no_place']);
        $at = "/orders/$order->id/payments/$try->id";
        $this->press($this->owner, "$at/back", ['amount' => '970', 'key' => (string) Str::uuid()])->assertSessionHasNoErrors();
        app(MoveOrder::class)($order->id, OrderState::New, $order->refresh()->version);
        app(MoveOrder::class)($order->id, OrderState::Confirmed, $order->refresh()->version);
        $send = fn () => app(StartParcel::class)->byHand($order->id, $order->refresh()->version, 'RedX', 'C1');
        try {
            $send();
            $this->fail('A parcel left while money was open.');
        } catch (ParcelRefused $e) {
            $this->assertSame('paying', $e->reason);
        }
        $this->assertSame(1, PayTry::forAPerson()->count());

        $this->seat($this->shop, $manager = $this->person('+8801712000098', 'Manager'), Role::Manager);
        $this->press($manager, "$at/settled")->assertForbidden();
        $this->press($this->owner, "$at/settled")->assertSessionHasNoErrors()->assertSessionHas('note', __('payments.settled'));
        $this->assertSame([0, 0, 'settled'], [PayTry::forAPerson()->count(), $order->refresh()->paid, PayBox::of($order, Member::query()->where('role', 'owner')->sole())[0]['state']]);
        $this->assertEquals(['amount' => 10000, 'trx' => 'LESS1'], json_decode((string) DB::table('audit_entries')->where('action', 'pay.settled')->value('after'), true));
        // It is over: not twice, not onto the order, not back through them, and the parcel may leave.
        $this->press($this->owner, "$at/settled")->assertSessionHasErrors('payment');
        $this->press($this->owner, "$at/place")->assertSessionHasErrors('payment');
        $this->press($this->owner, "$at/back", ['amount' => '1', 'key' => (string) Str::uuid()])->assertSessionHasErrors('amount');
        $this->assertSame('booked', $send()->state);
        $this->look($order)->assertDontSee(__('shopfront.bkash.said.no_place', ['amount' => '100'], 'bn')[0]);
    }

    public function test_only_money_without_a_place_is_settled(): void
    {
        $this->withKey($this->owner);
        foreach (['paid', 'lost', 'left'] as $end) {
            $order = $this->order();
            $try = $this->pay($order, $end) ?? PayTry::query()->latest('id')->firstOrFail();
            $this->press($this->owner, "/orders/$order->id/payments/$try->id/settled")->assertSessionHasErrors('payment');
            $this->assertNull($try->refresh()->settled_at);
        }
    }

    public function test_money_that_went_back_later_is_no_sale(): void
    {
        [$all, $part] = [$this->order(), $this->order()];
        foreach ([$all, $part] as $order) {
            $try = $this->pay($order, 'paid') ?? $this->fail();
            $try->update(['fee' => 1605]);
            foreach ([OrderState::Confirmed, OrderState::Packed, OrderState::Sent, OrderState::Delivered] as $to) {
                app(MoveOrder::class)($order->id, $to, $order->refresh()->version);
            }
            OrderCost::query()->create(['order_id' => $order->id, 'source' => 'person', 'amount' => 6000]);
            app(GiveBack::class)($try->id, $order === $all ? 107000 : 7000, (string) Str::uuid());
        }
        $in = Period::thisMonth();
        $left = fn (int $sales): int => $sales - 60000 - 6000 - 1605;
        $khata = app(Khata::class)->of($in);
        $this->assertSame([100000, 3210, $left(0) + $left(100000)], [$khata['sales'], $khata['pay'], $khata['left']]);
        $this->assertSame($khata['left'], array_sum(array_column(app(ByProduct::class)->of($in)['products'], 'left')));
        $this->assertSame($khata['left'], array_sum(array_column(app(ByCampaign::class)->of($in)['rows'], 'left')));
        $this->actingAs($this->owner)->get("/s/rongdhonu/orders/$part->id")->assertInertia(fn (Page $page) => $page->where('earned.sales', 100000)->where('earned.left', $left(100000)));
    }

    public function test_the_fee_is_lost_with_a_cancelled_order(): void
    {
        $order = $this->order();
        $try = $this->pay($order, 'paid') ?? $this->fail();
        $try->update(['fee' => 1605]);
        app(MoveOrder::class)($order->id, OrderState::Cancelled, $order->refresh()->version);
        app(GiveBack::class)($try->id, 107000, (string) Str::uuid());
        $khata = app(Khata::class)->of(Period::thisMonth());
        $this->assertSame([0, 1605, -1605], [$khata['sales'], $khata['pay'], $khata['left']]);
    }

    public function test_what_the_company_keeps_is_a_cost_of_the_order(): void
    {
        $order = $this->order();
        $try = $this->pay($order, 'paid') ?? $this->fail();
        // 10 taka of a coupon that the shop bears, and the fee.
        $try->update(['credited' => 106000, 'fee' => 1605]);
        $order->refresh();
        foreach ([OrderState::Confirmed, OrderState::Packed, OrderState::Sent, OrderState::Delivered] as $to) {
            $order = app(MoveOrder::class)($order->id, $to, $order->version);
        }
        OrderCost::query()->create(['order_id' => $order->id, 'source' => 'person', 'amount' => 6000]);
        $in = Period::thisMonth();
        $khata = app(Khata::class)->of($in);
        $left = 107000 - 60000 - 6000 - 2605;
        $this->assertSame([107000, 60000, 6000, 2605, $left], [$khata['sales'], $khata['goods'], $khata['courier'], $khata['pay'], $khata['left']]);
        $this->assertSame($left, array_sum(array_column(app(ByProduct::class)->of($in)['products'], 'left')));
        $this->assertSame($left, array_sum(array_column(app(ByCampaign::class)->of($in)['rows'], 'left')));
        $this->actingAs($this->owner)->get("/s/rongdhonu/orders/$order->id")->assertInertia(fn (Page $page) => $page->where('earned.pay', 2605)->where('earned.left', $left));
    }
}
