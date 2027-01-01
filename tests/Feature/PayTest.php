<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Couriers\Actions\StartParcel;
use App\Modules\Couriers\Models\CourierAccount;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Couriers\ParcelRefused;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Actions\TakePayment;
use App\Modules\Orders\Actions\WriteOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderPayment;
use App\Modules\Orders\OrderRefused;
use App\Modules\Orders\StaffOrder;
use App\Modules\Payments\Actions\BeginPay;
use App\Modules\Payments\Actions\ClaimPaid;
use App\Modules\Payments\Actions\FinishPay;
use App\Modules\Payments\Actions\GiveBack;
use App\Modules\Payments\Actions\SavePayAccount;
use App\Modules\Payments\Actions\SettleBack;
use App\Modules\Payments\Actions\SettleTry;
use App\Modules\Payments\Contracts\PayDoor;
use App\Modules\Payments\Jobs\AskBack;
use App\Modules\Payments\Jobs\AskTry;
use App\Modules\Payments\Models\PayAccount;
use App\Modules\Payments\Models\PayBack;
use App\Modules\Payments\Models\PayNumber;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Payments\PayFailed;
use App\Modules\Payments\PayKeys;
use App\Modules\Payments\PayRefused;
use App\Modules\Payments\Told;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Tenancy\Tenant;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Told "not paid" while the money is gone, a buyer pays twice. Told "paid" while it is not, the goods go for nothing. */
final class PayTest extends TestCase
{
    private const KEYS = ['username' => 'shop', 'password' => 'secret', 'app_key' => 'app-1234', 'app_secret' => 'more'];

    private User $owner;

    private Shop $shop;

    private Variant $saree;

    private DoorForTests $door;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        $this->owner = $this->person();
        $this->shop = $this->shop($this->owner);
        $this->enter();
        $this->saree = Variant::query()->create(['product_id' => Product::query()->create(['name' => 'Red saree', 'status' => 'live'])->id, 'price' => 50000]);
        app(StockBook::class)->move($this->saree->id, Kind::Opening, 50);
        $this->door = new DoorForTests;
        $this->app->instance(PayDoor::class, $this->door);
        app(SavePayAccount::class)->keys(self::KEYS);
    }

    private function enter(): void
    {
        app(Tenant::class)->actAs($this->owner->id);
        app(Tenant::class)->enter($this->shop);
    }

    /** 1,070 taka: two sarees and the delivery. */
    private function order(): Order
    {
        // @phpstan-ignore argument.type (the page of the shop has its own way in)
        return app(WriteOrder::class)->take(new StaffOrder(new Buyer('Labonee', '+8801819336200', 'House 14', 'dhaka'), Basket::of([$this->saree->id => 2]), 7000, 0, 107000), 'shop', (string) Str::uuid())->refresh();
    }

    private function begin(Order $order, int $amount = 107000, ?string $once = null): PayTry
    {
        return app(BeginPay::class)($order->id, $amount, $once ?? (string) Str::uuid(), fn (string $invoice) => "https://shop.test/pay/$invoice")->refresh();
    }

    private function finish(PayTry $try): PayTry
    {
        return app(FinishPay::class)($try->refresh(), true);
    }

    private function ask(PayTry $try): PayTry
    {
        (new AskTry($this->shop->id, $try->id))->handle(app(Tenant::class), $this->door, app(SettleTry::class));
        $this->enter();

        return $try->refresh();
    }

    private function askBack(PayBack $back): PayBack
    {
        (new AskBack($this->shop->id, $back->id))->handle(app(Tenant::class), $this->door, app(SettleBack::class));
        $this->enter();

        return $back->refresh();
    }

    /** @param Closure(): mixed $work */
    private function refused(Closure $work): string
    {
        try {
            $work();
        } catch (PayRefused $e) {
            return $e->why;
        }

        return 'taken';
    }

    /** @param Closure(): mixed $work */
    private function code(Closure $work): ?string
    {
        try {
            DB::transaction($work);
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }

        return null;
    }

    private function paidTry(?Order $order = null, int $amount = 107000): PayTry
    {
        return $this->finish($this->begin($order ?? $this->order(), $amount));
    }

    private function cancel(Order $order): void
    {
        app(MoveOrder::class)($order->id, OrderState::Cancelled, $order->refresh()->version);
    }

    private function parcelFor(Order $order): Parcel
    {
        $order->refresh()->state !== OrderState::New ?: app(MoveOrder::class)($order->id, OrderState::Confirmed, $order->version);
        $account = CourierAccount::query()->first() ?? CourierAccount::query()->create([
            'courier' => 'steadfast', 'keys' => ['api_key' => 'x', 'secret_key' => 'y'], 'key_end' => 'x', 'state' => 'ready',
            'door' => 'd', 'door_hash' => hash('sha256', 'd'), 'door_secret' => 's',
        ])->refresh();

        return app(StartParcel::class)($order->id, $order->refresh()->version, $account);
    }

    public function test_a_buyer_pays_and_comes_back_twice(): void
    {
        $order = $this->order();
        $try = $this->begin($order);
        $this->assertSame(['made', 0], [$try->state, $order->refresh()->paid]);

        $this->assertSame('paid', $this->finish($try)->state);
        $this->finish($try);
        app(FinishPay::class)($try->refresh(), false);

        $this->assertSame(1, $this->door->taken);
        $this->assertSame([107000, 'T1'], [$order->refresh()->paid, $try->refresh()->trx_id]);
        $line = OrderPayment::query()->sole();
        $this->assertSame([107000, 'bkash', 'T1', $try->id, null], [$line->amount, $line->how, $line->reference, $line->try_id, $line->by_name === null ? null : 'somebody']);
        $this->assertNotNull($try->placed_at);
        $this->assertSame('amount', $this->refused(fn () => $this->begin($order, 100)));
    }

    public function test_money_from_the_page_is_not_claimed_for_another_order(): void
    {
        $this->door->change = ['trx' => 'GATE1234'];
        $this->paidTry();
        PayNumber::query()->create(['how' => 'bkash', 'kind' => 'personal', 'number' => '01712000001']);
        $this->assertSame('used', $this->refused(fn () => app(ClaimPaid::class)($this->order()->id, 'bkash', '01712000001', 107000, 0, 'GATE1234', null, (string) Str::uuid())));
    }

    public function test_money_from_the_page_and_by_hand_is_one(): void
    {
        $hand = fn (Order $order) => app(TakePayment::class)($order->id, 7000, 'nagad', 'bkash gate-1234 Labonee', (string) Str::uuid());
        $this->door->change = ['trx' => 'GATE1234'];
        [$one, $two] = [$this->order(), $this->order()];
        $hand($one);
        $try = $this->paidTry($two);
        $this->assertSame(['paid', null, 'counted', 0], [$try->state, $try->placed_at, $try->reason, $two->refresh()->paid]);
        $this->actingAs($this->owner)->post("/s/{$this->shop->slug}/orders/$two->id/payments/$try->id/place")->assertSessionHasErrors(['payment' => __('payments.counted')]);
        $this->enter();

        $this->door->change = ['trx' => 'GATE5678'];
        $this->paidTry($three = $this->order());
        $this->assertSame(107000, $three->refresh()->paid);
        try {
            app(TakePayment::class)($this->order()->id, 7000, 'bkash', 'GATE5678', (string) Str::uuid());
            $this->fail('It counts twice.');
        } catch (OrderRefused $e) {
            $this->assertSame('used', $e->reason);
        }
    }

    public function test_money_that_fills_the_order_by_hand_and_comes_by_the_page_is_one(): void
    {
        $this->door->change = ['trx' => 'GATE1234'];
        $try = $this->begin($order = $this->order());
        // While the buyer is at bKash the seller writes it down.
        $this->door->meanwhile = fn () => app(TakePayment::class)($order->id, 107000, 'bkash', 'GATE1234', (string) Str::uuid());
        $this->assertSame(['paid', null, 'counted', 107000], [$this->finish($try)->state, $try->refresh()->placed_at, $try->reason, $order->refresh()->paid]);

        // Other money on a full order has no place, and that is something else.
        $this->door->change = ['trx' => 'GATE5678'];
        $try = $this->begin($order = $this->order());
        $this->door->meanwhile = fn () => app(TakePayment::class)($order->id, 107000, 'cash', null, (string) Str::uuid());
        $this->assertSame(['paid', 'no_place'], [$this->finish($try)->state, $try->refresh()->reason]);
    }

    public function test_the_own_rider_does_not_leave_while_money_has_no_place(): void
    {
        $this->door->change = ['trx' => 'GATE1234'];
        [$one, $two] = [$this->order(), $this->order()];
        app(TakePayment::class)($one->id, 7000, 'nagad', 'GATE1234', (string) Str::uuid());
        $try = $this->paidTry($two);
        foreach ([OrderState::Confirmed, OrderState::Packed] as $to) {
            app(MoveOrder::class)($two->id, $to, $two->refresh()->version, true);
        }
        try {
            app(MoveOrder::class)($two->id, OrderState::Sent, $two->refresh()->version);
            $this->fail('The rider would collect it once more.');
        } catch (OrderRefused $e) {
            $this->assertSame('claim', $e->reason);
        }
        $this->assertTrue(app(SettleTry::class)->settled($try->id));
        $this->assertSame(OrderState::Sent, app(MoveOrder::class)($two->id, OrderState::Sent, $two->refresh()->version)->state);
    }

    public function test_two_tabs_at_once_take_the_money_once(): void
    {
        $try = $this->begin($this->order());
        $second = null;
        $this->door->meanwhile = function () use ($try, &$second): void {
            $second = app(FinishPay::class)(PayTry::query()->findOrFail($try->id), true)->state;
        };
        $this->assertSame('paid', $this->finish($try)->state);
        $this->assertSame(['paying', 1], [$second, $this->door->taken]);
        $this->assertSame(1, OrderPayment::query()->count());
    }

    public function test_a_buyer_who_went_away_may_still_pay(): void
    {
        $try = $this->begin($this->order());
        $this->assertSame(['made', 'left'], [app(FinishPay::class)($try, false)->state, $try->refresh()->reason]);
        $this->assertSame(0, $this->door->taken);
        $this->assertSame('paid', $this->finish($try)->state);
        $this->assertNull($try->reason);
    }

    public function test_no_answer_and_then_it_was_paid(): void
    {
        $order = $this->order();
        $try = $this->begin($order);
        $this->door->finish = new PayFailed('unsure');
        $this->assertSame('unsure', $this->finish($try)->state);
        $this->assertSame(0, $order->refresh()->paid);
        // Nobody may pay a second time while nobody knows about the first.
        $this->assertSame('open', $this->refused(fn () => $this->begin($order)));
        $this->assertNotNull($try->refresh()->next_ask_at);

        $this->assertSame('paid', $this->ask($try)->state);
        $this->ask($try);
        $this->assertSame([107000, 1, 1], [$order->refresh()->paid, OrderPayment::query()->count(), $this->door->taken]);
    }

    public function test_no_answer_and_then_it_was_not_paid(): void
    {
        $order = $this->order();
        $try = $this->begin($order);
        $this->door->finish = new PayFailed('unsure');
        $this->door->says = new Told(false);
        $this->finish($try);
        // So soon it may only mean that they are still at it.
        $this->assertSame('unsure', $this->ask($try)->state);
        $this->travel(3)->minutes();
        $this->assertSame(['failed', 'refused', 0], [$this->ask($try)->state, $try->reason, $order->refresh()->paid]);
        // A question that comes late changes nothing any more.
        $this->door->says = null;
        $this->assertSame('failed', $this->ask($try)->state);
        $this->door->finish = null;
        $this->assertSame('paid', $this->paidTry($order)->state);
    }

    public function test_a_clear_no_is_the_end_and_a_fault_of_ours_is_not(): void
    {
        foreach (['refused' => 'failed', 'away' => 'failed', 'busy' => 'failed', 'unsure' => 'unsure'] as $why => $state) {
            $try = $this->begin($this->order());
            $this->door->finish = new PayFailed($why);
            $this->assertSame($state, $this->finish($try)->state, $why);
            $this->door->finish = null;
        }
        $try = $this->begin($this->order());
        $this->door->meanwhile = fn () => throw new \RuntimeException('broken');
        $this->assertSame('unsure', $this->finish($try)->state);
    }

    public function test_trouble_with_a_question_says_nothing_about_the_payment(): void
    {
        $try = $this->begin($this->order());
        $this->door->finish = new PayFailed('unsure');
        $this->finish($try);
        foreach (['refused', 'away', 'busy', 'keys'] as $why) {
            $this->door->trouble = new PayFailed($why);
            $this->assertSame('unsure', $this->ask($try)->state, $why);
        }
        $this->assertSame('refused', PayAccount::current()->sole()->state);
        // After a day nobody asks any more, and a person decides.
        $this->assertFalse(app(SettleTry::class)->never($try->id));
        $this->travel(25)->hours();
        $this->ask($try);
        $this->assertSame(['unsure', 'silent', null], [$try->state, $try->reason, $try->next_ask_at]);
        $this->assertTrue(app(SettleTry::class)->never($try->id));
        $this->assertSame(['failed', 'person'], [$try->refresh()->state, $try->reason]);
    }

    public function test_what_does_not_fit_is_never_taken_for_the_payment(): void
    {
        foreach ([['amount' => 100], ['invoice' => 'P-OTHER'], ['currency' => 'USD'], ['amount' => null]] as $wrong) {
            $order = $this->order();
            $try = $this->begin($order);
            $this->door->change = $wrong;
            $this->assertSame(['unsure', 'differs', null, 0], [$this->finish($try)->state, $try->reason, $try->next_ask_at, $order->refresh()->paid]);
            $this->door->change = [];
        }
        // Their number stands at another payment already.
        $first = $this->paidTry();
        $try = $this->begin($this->order());
        $this->door->change = ['trx' => $first->trx_id];
        $this->assertSame(['unsure', 'differs'], [$this->finish($try)->state, $try->reason]);
        $this->assertSame(1, OrderPayment::query()->count());
    }

    public function test_what_changed_while_the_buyer_was_away_is_seen_before_the_money_moves(): void
    {
        $cancelled = $this->order();
        $try = $this->begin($cancelled);
        $this->cancel($cancelled);
        $this->assertSame(['failed', 'closed'], [$this->finish($try)->state, $try->reason]);

        $byHand = $this->order();
        $try = $this->begin($byHand);
        app(TakePayment::class)($byHand->id, 50000, 'cash', null, (string) Str::uuid());
        $this->assertSame(['failed', 'amount'], [$this->finish($try)->state, $try->reason]);

        $sent = $this->order();
        $try = $this->begin($sent);
        $this->parcelFor($sent);
        $this->assertSame(['failed', 'parcel'], [$this->finish($try)->state, $try->reason]);
        $this->assertSame('parcel', $this->refused(fn () => $this->begin($sent)));

        // Two pages were open: the second would be paid too much.
        $twice = $this->order();
        [$one, $two] = [$this->begin($twice), $this->begin($twice)];
        $taken = $this->door->taken;
        $this->assertSame(['paid', 'failed'], [$this->finish($one)->state, $this->finish($two)->state]);
        $this->assertSame([$taken + 1, 107000], [$this->door->taken, $twice->refresh()->paid]);

        $old = $this->begin($this->order());
        $this->travel(24)->hours();
        $this->assertSame(['failed', 'late'], [$this->finish($old)->state, $old->reason]);
    }

    public function test_money_that_comes_when_the_order_takes_none_is_kept_for_a_person(): void
    {
        $order = $this->order();
        $try = $this->begin($order);
        $this->door->meanwhile = fn () => $this->cancel($order);
        $this->assertSame(['paid', 'no_place', null, 0], [$this->finish($try)->state, $try->reason, $try->placed_at, $order->refresh()->paid]);
        $this->ask($try);
        $this->assertNull($try->placed_at);

        // It goes back without a line on the order, because it never stood there.
        $back = app(GiveBack::class)($try->id, 107000, (string) Str::uuid());
        $this->assertSame(['done', 0, 0], [$back->state, OrderPayment::query()->count(), $order->refresh()->paid]);

        // Or the order is opened again, and it finds its place.
        $order = $this->order();
        $try = $this->begin($order);
        $this->door->meanwhile = fn () => $this->cancel($order);
        $this->finish($try);
        app(MoveOrder::class)($order->id, OrderState::New, $order->refresh()->version);
        app(SettleTry::class)->place($try->id);
        $this->assertSame([107000, null], [$order->refresh()->paid, $try->refresh()->reason]);
    }

    public function test_a_process_that_died_is_taken_up_by_the_clock(): void
    {
        $order = $this->order();
        $try = $this->begin($order);
        $try->update(['state' => 'paying', 'tried_at' => now()->subMinutes(4), 'next_ask_at' => now()->subMinute()]);
        $paid = $this->paidTry();
        $paid->update(['next_ask_at' => now()->addHour()]);
        app(Tenant::class)->enter(null);
        $due = DB::select('select * from payments_due(10)');
        $this->assertSame([[$this->shop->id, $try->id, null]], array_map(fn (\stdClass $row) => [$row->shop_id, $row->try_id, $row->back_id], $due));
        // Each one goes to one worker only.
        $this->assertSame([], DB::select('select * from payments_due(10)'));
        $this->enter();
        $this->assertSame('paid', $this->ask($try)->state);
        $this->assertSame(107000, $order->refresh()->paid);

        // Died between "paid" and the line on the order.
        $order = $this->order();
        $try = $this->begin($order);
        $try->update(['state' => 'paying', 'tried_at' => now()]);
        $try->update(['state' => 'paid', 'trx_id' => 'LOST1', 'paid_at' => now()]);
        $this->assertNotNull($this->ask($try)->placed_at);
        $this->assertSame(107000, $order->refresh()->paid);
    }

    public function test_what_the_company_keeps_is_asked_for_once(): void
    {
        $try = $this->paidTry();
        $this->assertSame([null, 107000], [$try->fee, $try->credited]);
        $this->door->fee = 1605;
        $this->assertSame([1605, null], [$this->ask($try)->fee, $try->next_ask_at]);

        $try = $this->paidTry();
        $this->door->trouble = new PayFailed('away');
        for ($i = 0; $i < 7; $i++) {
            $this->ask($try);
        }
        $this->assertSame(['paid', null, null], [$try->state, $try->fee, $try->next_ask_at]);
    }

    public function test_a_page_is_opened_once_for_a_press_and_not_without_end(): void
    {
        $order = $this->order();
        $once = (string) Str::uuid();
        $this->assertSame($this->begin($order, once: $once)->id, $this->begin($order, once: $once)->id);
        $this->assertSame(1, $this->door->opened);
        for ($i = 0; $i < 9; $i++) {
            $this->begin($order);
        }
        $this->assertSame('many', $this->refused(fn () => $this->begin($order)));
        $this->assertSame(['amount', 'amount', 'closed'], [$this->refused(fn () => $this->begin($this->order(), 99)), $this->refused(fn () => $this->begin($this->order(), 107001)), $this->refused(fn () => app(BeginPay::class)(999999, 100, (string) Str::uuid(), fn (string $x) => $x))]);

        $this->door->begin = new PayFailed('away');
        $this->assertSame('away', $this->refused(fn () => $this->begin($this->order())));
        $this->door->begin = new PayFailed('keys');
        $this->assertSame(['off', 'off'], [$this->refused(fn () => $this->begin($this->order())), $this->refused(fn () => $this->begin($this->order()))]);
        $this->assertSame('refused', PayAccount::current()->sole()->state);
        $this->assertSame(0, PayTry::query()->where('state', 'made')->whereNull('link')->count());
    }

    public function test_money_goes_back_in_parts_and_never_too_much(): void
    {
        $order = $this->order();
        $try = $this->paidTry($order);
        $give = app(GiveBack::class);
        $once = (string) Str::uuid();
        $back = $give($try->id, 20000, $once);
        $give($try->id, 20000, $once);
        $this->assertSame(['done', 'B1', 1], [$back->state, $back->trx_id, $this->door->given]);
        $this->assertSame(87000, $order->refresh()->paid);
        $line = OrderPayment::query()->where('amount', '<', 0)->sole();
        $this->assertSame([-20000, $back->id, null], [$line->amount, $line->back_id, $line->try_id]);

        $this->assertSame('soon', $this->refused(fn () => $give($try->id, 20000, (string) Str::uuid())));
        $this->assertSame(['more', 'more'], [$this->refused(fn () => $give($try->id, 87001, (string) Str::uuid())), $this->refused(fn () => $give($try->id, 99, (string) Str::uuid()))]);
        $this->travel(11)->minutes();
        $give($try->id, 20000, (string) Str::uuid());
        // Some of it was given back by hand.
        app(TakePayment::class)($order->id, -60000, 'cash', null, (string) Str::uuid());
        $this->assertSame('more', $this->refused(fn () => $give($try->id, 7001, (string) Str::uuid())));
        $this->travel(61)->days();
        $this->assertSame('late', $this->refused(fn () => $give($try->id, 7000, (string) Str::uuid())));
        $this->assertSame(2, $this->door->given);
        $this->assertSame('more', $this->refused(fn () => $give($this->begin($this->order())->id, 100, (string) Str::uuid())));
        $this->assertSame(2, DB::table('audit_entries')->where('action', 'pay.back')->where('after->amount', 20000)->count());
    }

    public function test_money_that_goes_back_without_an_answer(): void
    {
        $order = $this->order();
        $try = $this->paidTry($order);
        $this->door->giveBack = new PayFailed('unsure');
        $this->door->back = ['OLD' => 5000];
        $back = app(GiveBack::class)($try->id, 20000, (string) Str::uuid());
        $this->assertSame(['unsure', 107000], [$back->state, $order->refresh()->paid]);
        $this->assertSame('open', $this->refused(fn () => app(GiveBack::class)($try->id, 100, (string) Str::uuid())));
        // What the rider has to collect is not known yet.
        try {
            $this->parcelFor($order);
            $this->fail('The parcel should wait.');
        } catch (ParcelRefused $e) {
            $this->assertSame('going_back', $e->reason);
        }
        $this->assertSame('unsure', $this->askBack($back)->state);
        $this->door->back = ['OLD' => 5000, 'NEW' => 20000];
        $this->assertSame(['done', 'NEW', 87000], [$this->askBack($back)->state, $back->trx_id, $order->refresh()->paid]);
        $this->askBack($back);
        $this->assertSame(87000, $order->refresh()->paid);

        // One that is on its way is waited for, however long it takes. Sent again, it would arrive twice.
        $this->travel(11)->minutes();
        $slow = app(GiveBack::class)($try->id, 10000, (string) Str::uuid());
        $this->door->back = ['OLD' => 5000, 'NEW' => 20000, 'SLOW' => [10000, false]];
        $this->travel(2)->hours();
        $this->assertSame(['unsure', 87000], [$this->askBack($slow)->state, $order->refresh()->paid]);
        $this->door->back['SLOW'] = [10000, true];
        $this->assertSame(['done', 77000], [$this->askBack($slow)->state, $order->refresh()->paid]);
        app(TakePayment::class)($order->id, 10000, 'cash', null, (string) Str::uuid());

        // The next one of the same amount is not taken for the one before.
        $this->travel(11)->minutes();
        $second = app(GiveBack::class)($try->id, 20000, (string) Str::uuid());
        // The database stamped it with its own clock, so eleven minutes have passed for it.
        $this->assertSame(['failed', 87000], [$this->askBack($second)->state, $order->refresh()->paid]);
        $this->door->giveBack = new PayFailed('refused');
        $this->assertSame('failed', app(GiveBack::class)($try->id, 30000, (string) Str::uuid())->state);
        $this->assertSame('booking', $this->parcelFor($order)->state);
        $this->assertSame('parcel', $this->refused(fn () => app(GiveBack::class)($try->id, 100, (string) Str::uuid())));
    }

    public function test_money_that_went_back_does_not_stand_on_the_order(): void
    {
        foreach ([30000, 107000] as $part) {
            $order = $this->order();
            $try = $this->begin($order);
            $this->door->meanwhile = fn () => app(MoveOrder::class)($order->id, OrderState::Cancelled, $order->refresh()->version);
            $this->assertSame('no_place', $this->finish($try)->reason);
            $back = app(GiveBack::class)($try->id, $part, (string) Str::uuid());
            $this->assertSame('done', $back->state);
            app(MoveOrder::class)($order->id, OrderState::New, $order->refresh()->version);
            app(SettleTry::class)->place($try->id);
            $this->assertSame([0, null], [$order->refresh()->paid, $try->refresh()->placed_at]);
            $this->assertSame('PS009', $this->code(fn () => DB::table('order_payments')->insert(['shop_id' => $this->shop->id, 'order_id' => $order->id, 'amount' => 107000, 'how' => 'bkash', 'try_id' => $try->id, 'once_key' => (string) Str::uuid()])));
        }

        // The same while it is on its way.
        $order = $this->order();
        $try = $this->begin($order);
        $this->door->meanwhile = fn () => app(MoveOrder::class)($order->id, OrderState::Cancelled, $order->refresh()->version);
        $this->finish($try);
        app(MoveOrder::class)($order->id, OrderState::New, $order->refresh()->version);
        $this->door->giveBack = new PayFailed('unsure');
        app(GiveBack::class)($try->id, 107000, (string) Str::uuid());
        app(SettleTry::class)->place($try->id);
        $this->assertSame(0, $order->refresh()->paid);
        // It did not go. Now all of it is there again.
        PayBack::query()->orderByDesc('id')->firstOrFail()->update(['next_ask_at' => null]);
        $this->assertTrue(app(SettleBack::class)->never(PayBack::query()->orderByDesc('id')->firstOrFail()->id));
        app(SettleTry::class)->place($try->id);
        $this->assertSame(107000, $order->refresh()->paid);
    }

    public function test_money_goes_back_when_the_parcel_is_over(): void
    {
        foreach ([OrderState::Returned, OrderState::Delivered] as $end) {
            $order = $this->order();
            $try = $this->paidTry($order);
            foreach ([OrderState::Confirmed, OrderState::Packed] as $to) {
                app(MoveOrder::class)($order->id, $to, $order->refresh()->version);
            }
            app(StartParcel::class)->byHand($order->id, $order->refresh()->version, 'RedX', "C$order->id");
            app(MoveOrder::class)($order->id, OrderState::Sent, $order->refresh()->version);
            $this->assertSame('parcel', $this->refused(fn () => app(GiveBack::class)($try->id, 107000, (string) Str::uuid())));
            app(MoveOrder::class)($order->id, $end, $order->refresh()->version);
            $this->assertSame(['done', 0], [app(GiveBack::class)($try->id, 107000, (string) Str::uuid())->state, $order->refresh()->paid], $end->value);
        }
    }

    public function test_a_code_by_hand_waits_for_the_money_too(): void
    {
        $order = $this->order();
        $try = $this->paidTry($order);
        app(MoveOrder::class)($order->id, OrderState::Confirmed, $order->refresh()->version);
        $this->door->giveBack = new PayFailed('unsure');
        app(GiveBack::class)($try->id, 107000, (string) Str::uuid());
        $hand = fn () => app(StartParcel::class)->byHand($order->id, $order->refresh()->version, 'RedX', 'C1');
        try {
            $hand();
            $this->fail('The parcel should wait.');
        } catch (ParcelRefused $e) {
            $this->assertSame('going_back', $e->reason);
        }
        $this->assertSame('PS008', $this->code(fn () => Parcel::query()->create(['order_id' => $order->id, 'courier' => 'RedX', 'ref' => 'r', 'state' => 'booked', 'code' => 'C1'])));
        PayBack::query()->sole()->update(['next_ask_at' => null]);
        $this->assertTrue(app(SettleBack::class)->never(PayBack::query()->sole()->id));
        $hand();
        $this->assertSame(1, Parcel::query()->count());
    }

    public function test_a_yes_after_a_no_is_not_lost(): void
    {
        $order = $this->order();
        $try = $this->begin($order);
        // The clock asks while the first call is still running, and hears "not yet" after the time for it is over.
        $this->door->meanwhile = function () use ($try): void {
            $this->travel(3)->minutes();
            $this->door->says = new Told(false);
            $this->assertSame('failed', $this->ask($try)->state);
            $this->door->says = null;
        };
        $this->finish($try);
        $this->assertSame(['paid', 107000], [$try->refresh()->state, $order->refresh()->paid]);

        // One that does not fit is written into the log and changes nothing.
        $order = $this->order();
        $try = $this->begin($order);
        $this->door->meanwhile = function () use ($try): void {
            $this->travel(3)->minutes();
            $this->door->says = new Told(false);
            $this->ask($try);
            $this->door->change = ['amount' => 100];
        };
        $this->finish($try);
        $this->assertSame(['failed', 0], [$try->refresh()->state, $order->refresh()->paid]);
    }

    public function test_a_person_asks_once_more(): void
    {
        $order = $this->order();
        $try = $this->begin($order);
        $this->door->finish = new PayFailed('unsure');
        $this->finish($try);
        $this->assertFalse(app(SettleTry::class)->again($try->id), 'The clock still asks.');
        $this->door->trouble = new PayFailed('away');
        $this->travel(25)->hours();
        $this->assertSame([null, 1], [$this->ask($try)->next_ask_at, PayTry::forAPerson()->count()]);
        $this->assertTrue(app(SettleTry::class)->again($try->id));
        $this->assertFalse(app(SettleTry::class)->again($try->id), 'Pressed twice.');
        $this->door->trouble = null;
        $this->assertSame(['paid', 107000], [$this->ask($try)->state, $order->refresh()->paid]);

        $this->door->giveBack = new PayFailed('unsure');
        $back = app(GiveBack::class)($try->id, 10000, (string) Str::uuid());
        $this->door->back = ['SLOW' => [10000, false]];
        $this->travel(25)->hours();
        $this->assertNull($this->askBack($back)->next_ask_at);
        $this->assertTrue(app(SettleBack::class)->again($back->id));
        $this->door->back = ['SLOW' => 10000];
        $this->assertSame(['done', 97000], [$this->askBack($back)->state, $order->refresh()->paid]);
        $this->assertFalse(app(SettleBack::class)->again($back->id));
    }

    public function test_without_keys_a_person_has_to_look(): void
    {
        $try = $this->begin($this->order());
        $this->door->finish = new PayFailed('unsure');
        $this->finish($try);
        app(SavePayAccount::class)->off();
        $this->travel(200)->days();
        PayAccount::query()->update(['old_at' => now()->subDays(400)]);
        DB::select('select forget_old_pay_keys()');
        $this->assertNull(PayAccount::query()->sole()->keys);
        $this->assertSame(['unsure', null, 1], [$this->ask($try)->state, $try->next_ask_at, PayTry::forAPerson()->count()]);
    }

    public function test_an_account_that_was_taken_off_takes_nothing(): void
    {
        $try = $this->begin($order = $this->order());
        app(SavePayAccount::class)->off();
        $this->assertSame(['failed', 'changed', 0, 0], [$this->finish($try)->state, $try->refresh()->reason, $this->door->taken, $order->refresh()->paid]);
    }

    public function test_the_mark_of_one_order_opens_no_other(): void
    {
        $once = (string) Str::uuid();
        $first = $this->begin($this->order(), once: $once);
        $this->assertSame('changed', $this->refused(fn () => $this->begin($this->order(), once: $once)));
        $this->assertSame([$first->id], PayTry::query()->pluck('id')->all());
    }

    public function test_a_line_begins_with_an_open_page(): void
    {
        $order = $this->order();
        $line = ['order_id' => $order->id, 'account_id' => PayAccount::query()->value('id'), 'amount' => 107000];
        foreach ([['state' => 'paid', 'trx_id' => 'T', 'credited' => 107000, 'paid_at' => now()], ['state' => 'unsure'], ['trx_id' => 'T']] as $more) {
            $this->assertSame('PS006', $this->code(fn () => DB::table('pay_tries')->insert($line + $more + ['shop_id' => $this->shop->id, 'invoice' => Str::random(20), 'once_key' => (string) Str::uuid()])), (string) json_encode($more));
        }
    }

    public function test_the_keys_of_a_shop(): void
    {
        $first = PayAccount::current()->sole();
        $this->assertSame(['1234', 'ready'], [$first->key_end, $first->state]);
        $this->assertStringNotContainsString('secret', (string) DB::table('pay_accounts')->value('keys'));
        $this->assertArrayNotHasKey('keys', $first->toArray());
        $try = $this->paidTry();

        $this->door->check = new PayFailed('keys');
        try {
            app(SavePayAccount::class)->keys(['app_key' => 'app-9999'] + self::KEYS);
            $this->fail('Wrong keys were kept.');
        } catch (PayFailed) {
            $this->assertSame('1234', PayAccount::current()->sole()->key_end);
        }
        $this->door->check = null;
        $first->update(['state' => 'refused']);
        app(SavePayAccount::class)->keys(['password' => 'new'] + self::KEYS);
        $this->assertSame([$first->id, 'ready', 'new'], [PayAccount::current()->sole()->id, $first->refresh()->state, $first->words()->password]);

        // Another account: what was paid into the old one goes back from the old one.
        app(SavePayAccount::class)->keys(['app_key' => 'app-9999'] + self::KEYS);
        $this->assertSame('9999', PayAccount::current()->sole()->key_end);
        app(GiveBack::class)($try->id, 1000, (string) Str::uuid());
        $this->assertSame('app-1234', $this->door->lastKey);
        app(SavePayAccount::class)->off();
        $this->assertSame('off', $this->refused(fn () => $this->begin($this->order())));
        $this->assertSame(3, DB::table('audit_entries')->where('action', 'pay.keys_saved')->count());

        DB::connection('pgsql')->select('select forget_old_pay_keys()');
        $this->assertNotNull($first->refresh()->keys);
        PayAccount::query()->update(['old_at' => now()->subDays(62)]);
        DB::select('select forget_old_pay_keys()');
        $this->assertNull($first->refresh()->keys);
        $this->assertSame('off', $this->refused(fn () => app(GiveBack::class)($try->id, 2000, (string) Str::uuid())));
    }

    public function test_the_database_holds_the_rules_too(): void
    {
        $order = $this->order();
        $try = $this->paidTry($order, 50000);
        $change = fn (array $what) => $this->code(fn () => PayTry::query()->whereKey($try->id)->update($what));
        $this->assertSame(['PS006', 'PS006', '42501', '42501'], [$change(['state' => 'failed', 'paid_at' => null, 'trx_id' => null, 'placed_at' => null]), $change(['trx_id' => 'OTHER']), $change(['amount' => 1]), $change(['order_id' => 1])]);
        $line = fn (array $more) => $this->code(fn () => OrderPayment::query()->create($more + ['order_id' => $order->id, 'once_key' => (string) Str::uuid(), 'amount' => 50000, 'how' => 'bkash']));
        $made = $this->begin($this->order());
        $this->assertSame(['23505', 'PS009', 'PS009'], [$line(['try_id' => $try->id]), $line(['try_id' => $made->id]), $line(['try_id' => $try->id, 'amount' => 100])]);
        $back = fn (int $amount, array $more = []) => $this->code(fn () => PayBack::query()->create($more + ['try_id' => $try->id, 'once_key' => (string) Str::uuid(), 'amount' => $amount]));
        $this->assertSame(['PS009', 'PS009', null, '23505'], [$back(50001), $back(100, ['state' => 'done', 'trx_id' => 'X', 'done_at' => now()]), $back(100), $back(200)]);
        // Money on its way back, and a parcel written past our own check.
        app(MoveOrder::class)($order->id, OrderState::Confirmed, $order->refresh()->version);
        $this->assertSame('PS008', $this->code(function () use ($order): void {
            $account = CourierAccount::query()->create(['courier' => 'steadfast', 'keys' => ['api_key' => 'x', 'secret_key' => 'y'], 'key_end' => 'x', 'door' => 'd', 'door_hash' => hash('sha256', 'd'), 'door_secret' => 's']);
            Parcel::query()->create(['order_id' => $order->id, 'account_id' => $account->id, 'courier' => 'steadfast', 'ref' => 'r']);
        }));
        // An order whose payment nobody knows about does not go to the bin; one whose page was only opened does.
        $this->door->finish = new PayFailed('unsure');
        $open = $this->begin($this->order());
        $this->finish($open);
        $this->cancel(Order::query()->findOrFail($open->order_id));
        $this->cancel(Order::query()->findOrFail($made->order_id));
        $this->assertSame(['PS011', null], [$this->code(fn () => Order::query()->whereKey($open->order_id)->update(['binned_at' => now()])), $this->code(fn () => Order::query()->whereKey($made->order_id)->update(['binned_at' => now()]))]);
        $this->assertSame(['failed', 'closed'], [$this->finish($made)->state, $made->reason]);
    }

    public function test_another_shop_sees_and_asks_nothing(): void
    {
        $try = $this->paidTry();
        $other = $this->shop($this->person('+8801712000002', 'Karim'), 'karim-store');
        app(Tenant::class)->enter($other);
        $this->assertSame([0, 0], [PayTry::query()->count(), PayAccount::query()->count()]);
        (new AskTry($other->id, $try->id))->handle(app(Tenant::class), $this->door, app(SettleTry::class));
        app(Tenant::class)->enter($other);
        $this->assertSame('PS404', $this->code(fn () => PayBack::query()->create(['try_id' => $try->id, 'once_key' => (string) Str::uuid(), 'amount' => 100])));
    }
}

/** Stands in for bKash. Does what the test says. */
final class DoorForTests implements PayDoor
{
    public int $opened = 0;

    public int $taken = 0;

    public int $given = 0;

    public ?PayFailed $check = null;

    public ?PayFailed $begin = null;

    public ?PayFailed $finish = null;

    public ?PayFailed $trouble = null;

    public ?PayFailed $giveBack = null;

    public ?Closure $meanwhile = null;

    /** @var array<string, mixed> */
    public array $change = [];

    /** What a question hears. Without it: paid. */
    public ?Told $says = null;

    public ?int $fee = null;

    /** @var array<string, int|array{int, bool}> */
    public array $back = [];

    public string $lastKey = '';

    /** @var array<string, array{string, int, string}> */
    private array $pages = [];

    public function check(PayKeys $keys): void
    {
        $this->check === null ?: throw $this->check;
    }

    public function begin(PayKeys $keys, string $invoice, int $amount, string $back): array
    {
        $this->begin === null ?: throw $this->begin;
        $id = 'PAY'.++$this->opened;
        $this->pages[$id] = [$invoice, $amount, 'T'.$this->opened];

        return ['id' => $id, 'link' => 'https://pay.test/'.$id];
    }

    public function finish(PayKeys $keys, string $paymentId): Told
    {
        $this->taken++;
        $meanwhile = $this->meanwhile;
        $this->meanwhile = null;
        $meanwhile === null ?: $meanwhile();
        $this->finish === null ?: throw $this->finish;

        return $this->told($paymentId);
    }

    public function ask(PayKeys $keys, string $paymentId): Told
    {
        $this->trouble === null ?: throw $this->trouble;

        return $this->says ?? $this->told($paymentId, $this->fee);
    }

    public function giveBack(PayKeys $keys, string $paymentId, string $trx, int $amount, string $about): string
    {
        $this->given++;
        $this->lastKey = $keys->appKey;
        $this->giveBack === null ?: throw $this->giveBack;

        return 'B'.$this->given;
    }

    public function gaveBack(PayKeys $keys, string $paymentId, string $trx): array
    {
        return array_map(fn (int|array $one) => is_int($one) ? [$one, true] : $one, $this->back);
    }

    private function told(string $id, ?int $fee = null): Told
    {
        [$invoice, $amount, $trx] = $this->pages[$id];
        $what = $this->change + ['trx' => $trx, 'amount' => $amount, 'currency' => 'BDT', 'invoice' => $invoice];

        return new Told(true, $what['trx'], $what['amount'], $what['currency'], $what['invoice'], $amount, $fee, $amount);
    }
}
