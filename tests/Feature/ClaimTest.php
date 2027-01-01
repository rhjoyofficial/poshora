<?php

namespace Tests\Feature;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Couriers\Actions\StartParcel;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Couriers\ParcelRefused;
use App\Modules\Messages\Actions\SendNews;
use App\Modules\Messages\Enums\News;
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
use App\Modules\Payments\Actions\ClaimPaid;
use App\Modules\Payments\Actions\DecideClaim;
use App\Modules\Payments\Jobs\TellOfNumber;
use App\Modules\Payments\Models\PayClaim;
use App\Modules\Payments\Models\PayNumber;
use App\Modules\Payments\PayRefused;
use App\Modules\Payments\Taking;
use App\Modules\Payments\Trx;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Enums\Role;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Hosts;
use App\Support\Tenancy\Tenant;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\PlanCase;

/** The word of a buyer is no money. The word of the shop is, and each transaction counts once. */
final class ClaimTest extends PlanCase
{
    private const NAGAD = '01712000001';

    private function number(string $how = 'nagad', int $charge = 0): PayNumber
    {
        return PayNumber::query()->create(['how' => $how, 'kind' => $how === 'bank' ? null : 'personal', 'number' => self::NAGAD, 'charge' => $charge,
            'bank' => $how === 'bank' ? 'Sample Bank' : null, 'holder' => $how === 'bank' ? 'Rongdhonu' : null]);
    }

    private function claim(Order $order, string $trx = '9J70KQ2M5T', int $amount = 57000, int $charge = 0): PayClaim
    {
        return app(ClaimPaid::class)($order->id, 'nagad', self::NAGAD, $amount, $charge, $trx, '01812000001', (string) Str::uuid());
    }

    private function why(Closure $work): string
    {
        try {
            $work();
        } catch (PayRefused $e) {
            return $e->why;
        } catch (OrderRefused $e) {
            return $e->reason;
        }

        return 'went through';
    }

    /**
     * @param  array<string, string|int>  $more
     * @return TestResponse<Response>
     */
    private function sends(Order $order, array $more = []): TestResponse
    {
        $answer = $this->post(Hosts::url($this->shop->address(), "/o/$order->token/send"), $more + [
            'once' => (string) Str::uuid(), 'how' => 'nagad', 'to' => self::NAGAD, 'amount' => 57000, 'charge' => 0, 'trx' => '9j70 kq2m5t', 'sender' => '01812-000001',
        ]);
        $this->enter();

        return $answer;
    }

    public function test_a_claim_is_no_money_until_the_shop_says_yes(): void
    {
        $this->number();
        $order = $this->written();
        $claim = $this->claim($order);
        self::assertSame([0, 'waiting'], [$order->refresh()->paid, $claim->refresh()->state]);

        self::assertSame(0, app(DecideClaim::class)->yes($claim->id, 57000));
        $line = OrderPayment::query()->where('order_id', $order->id)->firstOrFail();
        self::assertSame([57000, 57000, 'nagad', '9J70KQ2M5T', $claim->id], [$order->refresh()->paid, $line->amount, $line->how, $line->reference, $line->claim_id]);
        self::assertSame('decided', $this->why(fn () => app(DecideClaim::class)->yes($claim->id, 57000)));
        self::assertSame('decided', $this->why(fn () => app(DecideClaim::class)->no($claim->id, 'not_come')));
        self::assertSame(57000, $order->refresh()->paid);
    }

    public function test_one_transaction_pays_one_order(): void
    {
        $this->number();
        [$one, $two] = [$this->written(), $this->written()];
        $claim = $this->claim($one);
        self::assertSame('used', $this->why(fn () => $this->claim($two)));

        // A slip of a stranger does not stop the one who really paid.
        app(DecideClaim::class)->no($claim->id, 'not_come');
        $real = $this->claim($two);
        app(DecideClaim::class)->yes($real->id, 57000);
        self::assertSame('used', $this->why(fn () => $this->claim($one)));
        self::assertSame([0, 57000], [$one->refresh()->paid, $two->refresh()->paid]);
    }

    public function test_the_same_money_does_not_count_under_another_spelling(): void
    {
        $this->number();
        $this->number('bank');
        $bank = fn (Order $order, string $trx) => app(ClaimPaid::class)($order->id, 'bank', '1234567890', 57000, 0, (string) Trx::read('bank', $trx), 'Labonee', (string) Str::uuid());
        app(DecideClaim::class)->yes($bank($this->written(), 'FT-2027/0099')->id, 57000);
        foreach (['FT20270099', 'ft 2027-0099', 'FT2027OO99'] as $again) {
            self::assertSame('used', $this->why(fn () => $bank($this->written(), $again)), $again);
        }
        $this->claim($this->written(), '9J70KQ2M5T');
        self::assertSame('used', $this->why(fn () => $this->claim($this->written(), '9J7OKQ2M5T')));
    }

    public function test_money_that_counts_in_another_way_is_not_claimed_and_the_other_way_round(): void
    {
        $this->number();
        $take = fn (Order $order, string $reference) => app(TakePayment::class)($order->id, 7000, 'nagad', $reference, (string) Str::uuid());
        $take($this->written(), 'trx: no');
        $take($this->written(), ' 9j70-kq2m5t ');
        self::assertSame('used', $this->why(fn () => $this->claim($this->written())), 'written by hand before');

        // It was written on another order while the claim waited.
        $claim = $this->claim($this->written(), 'WAITS1234');
        $take($this->written(), 'WAITS1234');
        self::assertSame('used', $this->why(fn () => app(DecideClaim::class)->yes($claim->id, 57000)));
        self::assertSame('waiting', $claim->refresh()->state);

        app(DecideClaim::class)->yes($this->claim($this->written(), 'COUNTS123')->id, 57000);
        self::assertSame('used', $this->why(fn () => $take($this->written(), 'counts 123')));
        // Giving money back names the same number, and a payment in cash is none of a wallet.
        $paid = Order::query()->where('paid', 57000)->firstOrFail();
        app(TakePayment::class)($paid->id, -1000, 'nagad', 'COUNTS123', (string) Str::uuid());
        self::assertSame(56000, $paid->refresh()->paid);
    }

    public function test_money_that_came_and_went_does_not_pay_another_order(): void
    {
        $this->number();
        foreach (['went_back', 'written'] as $i => $reason) {
            $claim = $this->claim($this->written(), "TRX00000$i");
            app(DecideClaim::class)->no($claim->id, $reason);
            self::assertSame('used', $this->why(fn () => $this->claim($this->written(), "TRX00000$i")), $reason);
        }
    }

    public function test_it_does_not_pay_in_another_shop_of_the_same_owner_either(): void
    {
        $this->number();
        $claim = $this->claim($this->written());
        app(DecideClaim::class)->yes($claim->id, 57000);
        $first = $this->shop;
        $second = $this->shop($this->owner, 'second');
        $tenant = app(Tenant::class);
        $tenant->run($second, function () use ($second): void {
            $second->update(['status' => 'live']);
            $this->number();
        });
        $variant = $this->saree;
        $order = $tenant->run($second, function () {
            $this->saree = Variant::query()->create(['product_id' => Product::query()->create(['name' => 'Blue saree', 'status' => 'live'])->id, 'price' => 50000]);
            app(StockBook::class)->move($this->saree->id, Kind::Opening, 5);

            return $this->written();
        });
        $tenant->run($second, function () use ($order): void {
            $again = $this->claim($order);
            self::assertSame('used', $this->why(fn () => app(DecideClaim::class)->yes($again->id, 57000)));
            self::assertSame(['waiting', 0], [$again->refresh()->state, $order->refresh()->paid]);
        });
        $this->saree = $variant;
        self::assertSame($first->id, $this->shop->id);
    }

    public function test_what_came_counts_and_not_what_was_said(): void
    {
        $this->number('nagad', 185);
        self::assertSame(1100, PayNumber::query()->firstOrFail()->chargeOn(57000));
        $cases = [
            // came, on the order, left over
            [58100, 57000, 0], [57000, 57000, 0], [57500, 57000, 0], [30000, 30000, 0], [68100, 57000, 10000],
        ];
        foreach ($cases as $i => [$came, $placed, $over]) {
            $order = $this->written();
            $claim = $this->claim($order, "TRX00000$i", 57000, 1100);
            self::assertSame([$over, $placed], [app(DecideClaim::class)->yes($claim->id, $came), $order->refresh()->paid], "case $came");
        }
    }

    public function test_an_order_that_is_paid_takes_no_more_and_the_claim_stays_for_an_answer(): void
    {
        $this->number();
        $order = $this->written();
        $claim = $this->claim($order);
        app(TakePayment::class)($order->id, 57000, 'nagad', '9J70KQ2M5T', (string) Str::uuid());
        self::assertSame('closed', $this->why(fn () => app(DecideClaim::class)->yes($claim->id, 57000)));
        self::assertSame('waiting', $claim->refresh()->state);
        app(DecideClaim::class)->no($claim->id, 'written');
        self::assertSame(57000, $order->refresh()->paid);
    }

    public function test_nothing_else_is_asked_while_a_claim_waits(): void
    {
        $this->number();
        $order = $this->written();
        $claim = $this->claim($order);
        self::assertSame('open', Taking::not($order->refresh(), 57000));
        self::assertSame('open', $this->why(fn () => $this->claim($order, 'OTHER12345')));
        app(DecideClaim::class)->no($claim->id, 'not_come');
        self::assertNull(Taking::not($order->refresh(), 57000));
    }

    public function test_the_same_press_twice_makes_one_claim_and_there_is_an_end_to_trying(): void
    {
        $this->number();
        $order = $this->written();
        $key = (string) Str::uuid();
        $twice = array_map(fn () => app(ClaimPaid::class)($order->id, 'nagad', self::NAGAD, 57000, 0, '9J70KQ2M5T', null, $key)->id, [1, 2]);
        self::assertSame($twice[0], $twice[1]);
        app(DecideClaim::class)->no($twice[0], 'not_come');
        foreach (range(1, 9) as $i) {
            app(DecideClaim::class)->no($this->claim($order, "TRX00000$i")->id, 'not_come');
        }
        self::assertSame('many', $this->why(fn () => $this->claim($order, 'TRX999999')));
    }

    public function test_the_database_keeps_the_rules_by_itself(): void
    {
        $this->number();
        $order = $this->written();
        $row = ['order_id' => $order->id, 'how' => 'nagad', 'sent_to' => self::NAGAD, 'trx' => 'ABC12345', 'asked' => 57000];
        self::assertSame('PS006', $this->code(fn () => PayClaim::query()->create(['once_key' => Str::uuid(), 'state' => 'yes', 'came' => 57000] + $row)));
        $claim = PayClaim::query()->create(['once_key' => Str::uuid()] + $row);
        $pay = fn (int $amount) => fn () => OrderPayment::query()->create(['order_id' => $order->id, 'once_key' => Str::uuid(), 'amount' => $amount, 'how' => 'nagad', 'claim_id' => $claim->id]);
        self::assertSame('PS009', $this->code($pay(57000)), 'nobody has seen the money');
        self::assertSame('23514', $this->code(fn () => $claim->update(['state' => 'yes'])), 'yes needs a sum');
        self::assertSame('23514', $this->code(fn () => $claim->fresh()?->update(['state' => 'no'])), 'no needs a reason');
        self::assertSame('42501', $this->code(fn () => DB::table('pay_claims')->where('id', $claim->id)->update(['trx' => 'OTHER1234'])));
        self::assertSame('42501', $this->code(fn () => DB::table('pay_claims')->where('id', $claim->id)->delete()));
        $claim->fresh()?->update(['state' => 'yes', 'came' => 30000]);
        self::assertSame('PS009', $this->code($pay(57000)), 'more than came');
        self::assertSame('PS006', $this->code(fn () => $claim->fresh()?->update(['state' => 'no', 'reason' => 'not_come'])));
    }

    /** @return array<string, array{string, string, string|null}> */
    public static function numbers(): array
    {
        return [
            'blanks and small letters' => ['bkash', ' 9j70 kq2m5t ', '9J70KQ2M5T'], 'Bangla digits' => ['nagad', '৭১২৩৪৫৬৭', '71234567'],
            'a full stop from the SMS' => ['bkash', '9J70KQ2M5T.', '9J70KQ2M5T'], 'hidden signs' => ['bkash', "9J70\u{200B}KQ2M5T", '9J70KQ2M5T'],
            'words' => ['bkash', 'I have sent it', null], 'no digit' => ['bkash', 'ABCDEFGH', null], 'short' => ['bkash', 'A1', null], 'nothing' => ['bkash', '', null],
            'bank with strokes' => ['bank', 'ft-2027/0099', 'FT-2027/0099'], 'wallet with strokes' => ['bkash', 'FT-2027/0099', null], 'a script' => ['bank', '<b>1234</b>', null],
        ];
    }

    #[DataProvider('numbers')]
    public function test_the_number_is_read_as_people_copy_it(string $how, string $typed, ?string $read): void
    {
        self::assertSame($read, Trx::read($how, $typed));
    }

    public function test_the_buyer_reads_where_to_send_and_tells_the_number(): void
    {
        $this->number('nagad', 185);
        $order = $this->written();
        $page = Hosts::url($this->shop->address(), "/o/$order->token");
        $this->get($page)->assertOk()->assertSee('/send', false)->assertSee('name="how" value="nagad"', false);
        $this->get("$page/send?how=nagad&what=all")->assertOk()->assertSee(self::NAGAD)->assertSee('581')->assertSee('name="charge" value="1100"', false);
        $this->get("$page/send?how=bkash&what=all")->assertRedirect(Hosts::url($this->shop->address(), "/o/$order->token#pay"));
        $this->enter();

        $this->sends($order, ['trx' => 'I sent it'])->assertStatus(422)->assertSee('trx-problem', false);
        $this->sends($order, ['sender' => '12'])->assertStatus(422)->assertSee('sender-problem', false);
        self::assertSame(0, PayClaim::query()->count());
        $this->sends($order, ['charge' => 1100])->assertRedirect(Hosts::url($this->shop->address(), "/o/$order->token#pay"));
        $claim = PayClaim::query()->firstOrFail();
        self::assertSame(['9J70KQ2M5T', '01812000001', 57000, 1100, 0], [$claim->trx, $claim->sender, $claim->asked, $claim->charge, $order->refresh()->paid]);
        // It is looked at. Nothing more is asked, and what the rider gets is not known yet.
        $this->get($page)->assertSee('2M5T')->assertDontSee('9J70KQ2M5T')->assertDontSee('name="how"', false)->assertDontSee(__('shopfront.track.pay'));
        $this->enter();
        app(DecideClaim::class)->no($claim->id, 'not_come');
        $this->get($page)->assertSee('2M5T')->assertSee('name="how"', false);
    }

    public function test_what_the_page_did_not_say_is_not_believed(): void
    {
        $this->number();
        $order = $this->written();
        foreach ([['charge' => 9000], ['charge' => 50], ['amount' => 0], ['amount' => '57000x'], ['to' => '<b>x</b>'], ['once' => 'x'], ['how' => 'rocket'], ['amount' => 9999900]] as $bad) {
            $this->sends($order, $bad)->assertRedirect(Hosts::url($this->shop->address(), "/o/$order->token?pay=call#pay"));
        }
        self::assertSame(0, PayClaim::query()->count());
        // Changed while the buyer was in the app: it was sent to the old one, and the shop sees that.
        PayNumber::query()->firstOrFail()->update(['number' => '01912000009']);
        $this->sends($order)->assertRedirect(Hosts::url($this->shop->address(), "/o/$order->token#pay"));
        self::assertSame(self::NAGAD, PayClaim::query()->value('sent_to'));
        $this->actingAs($this->owner)->get("/s/{$this->shop->slug}/orders/payments")->assertOk()
            ->assertInertia(fn ($page) => $page->where('claims.0.ours', false)->where('claims.0.trx', '9J70KQ2M5T')->where('claims.0.number', $order->number));
    }

    public function test_only_who_may_see_orders_answers_and_only_for_their_own_order(): void
    {
        $this->number();
        [$order, $other] = [$this->written(), $this->written()];
        $claim = $this->claim($order);
        $base = "/s/{$this->shop->slug}/orders";
        $packer = $this->person('+8801712000088', 'Packer');
        $this->seat($this->shop, $packer, Role::Packer);
        $this->actingAs($packer)->post("$base/$order->id/claims/$claim->id/yes", ['came' => '570'])->assertForbidden();
        $stranger = $this->person('+8801712000099', 'Stranger');
        $this->actingAs($stranger)->post("$base/$order->id/claims/$claim->id/yes", ['came' => '570'])->assertNotFound();
        $this->actingAs($this->owner)->post("$base/$other->id/claims/$claim->id/yes", ['came' => '570'])->assertNotFound();
        $this->actingAs($this->owner)->post("$base/$order->id/claims/$claim->id/yes", ['came' => 'much'])->assertSessionHasErrors('came');
        $this->enter();
        self::assertSame('waiting', $claim->refresh()->state);
        $this->actingAs($this->owner)->post("$base/$order->id/claims/$claim->id/yes", ['came' => '570'])->assertSessionHasNoErrors()->assertRedirect();
        $this->enter();
        self::assertSame([57000, 'yes'], [$order->refresh()->paid, $claim->refresh()->state]);
    }

    public function test_only_the_owner_says_where_the_money_goes_and_hears_of_it(): void
    {
        $url = "/s/{$this->shop->slug}/pay/numbers";
        $new = ['kind' => 'personal', 'number' => '০১৭১২ ০০০০০১', 'charge' => '1.85', 'is_on' => true, 'holder' => null];
        $manager = $this->person('+8801712000088', 'Manager');
        $this->seat($this->shop, $manager, Role::Manager);
        $this->withKey($manager);
        $this->actingAs($manager)->post("$url/nagad", $new)->assertForbidden();
        // Without the key the person is asked for it first.
        $this->withKey($this->owner);
        $this->actingAs($this->owner)->post("$url/nagad", $new)->assertRedirect('/prove');
        $this->enter();
        self::assertSame(0, PayNumber::query()->count());

        $this->withSession(['proved_at' => now()->getTimestamp()]);
        $this->actingAs($this->owner)->post("$url/nagad", $new)->assertSessionHasNoErrors()->assertRedirect("/s/{$this->shop->slug}/pay");
        $this->enter();
        $one = PayNumber::query()->firstOrFail();
        self::assertSame(['nagad', self::NAGAD, 185, true], [$one->how, $one->number, $one->charge, $one->is_on]);
        Queue::assertPushed(TellOfNumber::class, 1);
        // Changed while it is off, and then switched on: that is news too.
        $this->actingAs($this->owner)->post("$url/nagad", ['number' => '01912000009', 'is_on' => false] + $new);
        Queue::assertPushed(TellOfNumber::class, 1);
        $this->actingAs($this->owner)->post("$url/nagad", ['number' => '01912000009'] + $new);
        Queue::assertPushed(TellOfNumber::class, 2);
        foreach ([['number' => '0171'], ['charge' => '6'], ['charge' => 'x'], ['kind' => 'king']] as $bad) {
            $this->actingAs($this->owner)->post("$url/nagad", $bad + $new)->assertSessionHasErrors(array_key_first($bad));
        }
        $this->actingAs($this->owner)->post("$url/paypal", $new)->assertNotFound();
        $this->actingAs($this->owner)->post("$url/bank", ['number' => '1234567890123', 'bank' => 'Sample Bank', 'holder' => 'Rongdhonu', 'routing' => '12345', 'is_on' => true])->assertSessionHasErrors('routing');
        $this->actingAs($this->owner)->post("$url/rocket", ['number' => '017120000012'] + $new)->assertSessionHasNoErrors();
        $this->enter();
        self::assertSame(['nagad', 'rocket'], PayNumber::query()->orderBy('how')->pluck('how')->all());
    }

    public function test_the_rule_for_everybody_asks_the_right_sum_and_goes_with_the_order(): void
    {
        $this->number();
        foreach ([['nothing', null, 0], ['delivery', null, 7000], ['sum', 20000, 20000], ['percent', 33, 18900], ['all', null, 57000], ['sum', 9900000, 57000]] as [$ahead, $amount, $asked]) {
            ShopFront::mine()->update(['ahead' => $ahead, 'ahead_amount' => $amount]);
            self::assertSame($asked, $this->fromThePage()->refresh()->asked_advance, $ahead);
        }
        ShopFront::mine()->update(['ahead' => 'percent', 'ahead_amount' => 50]);
        $order = $this->written();
        self::assertSame(28500, $order->asked_advance);
        $two = app(WriteOrder::class)->change($order->id, $order->version, new StaffOrder(new Buyer('Labonee', '+8801819336200', 'House 14', 'dhaka'), Basket::of([$this->saree->id => 2]), 7000, 0, 107000));
        self::assertSame(53500, $two->asked_advance);
        // Confirming without it has to be said on purpose.
        self::assertSame('advance', $this->why(fn () => app(MoveOrder::class)($two->id, OrderState::Confirmed, $two->version)));
        app(TakePayment::class)($two->id, 53500, 'nagad', null, (string) Str::uuid());
        self::assertSame('confirmed', app(MoveOrder::class)($two->id, OrderState::Confirmed, $two->refresh()->version)->state->value);
    }

    public function test_who_says_the_money_is_sent_is_not_asked_again_and_the_parcel_waits(): void
    {
        $this->number();
        ShopFront::mine()->update(['ahead' => 'delivery', 'phone' => '+8801712000001', 'show_phone' => true]);
        $order = $this->written();
        $claim = $this->claim($order, amount: 7000);
        $ask = fn () => app(SendNews::class)($this->shop, [$order->id], News::Ask);
        self::assertSame([$order->id => 'paying'], $ask()['not']);
        $this->actingAs($this->owner)->post("/s/{$this->shop->slug}/orders/$order->id/happened", ['what' => 'asked'])->assertRedirect();
        $this->enter();
        self::assertSame(0, $order->events()->where('kind', 'asked')->count());

        $order = app(MoveOrder::class)($order->id, OrderState::Confirmed, $order->refresh()->version, withoutAdvance: true);
        $order = app(MoveOrder::class)($order->id, OrderState::Packed, $order->version);
        $book = fn () => app(StartParcel::class)->byHand($order->id, $order->refresh()->version, 'Pathao', 'X1');
        try {
            $book();
            self::fail('the rider would collect the wrong sum');
        } catch (ParcelRefused $e) {
            self::assertSame('paying', $e->reason);
        }
        app(DecideClaim::class)->no($claim->id, 'not_come');
        $book();
        self::assertSame(1, Parcel::query()->where('order_id', $order->id)->count());
    }

    public function test_the_rule_is_saved_from_the_settings_page(): void
    {
        $url = "/s/{$this->shop->slug}/settings";
        $now = [];
        $this->actingAs($this->owner)->get($url)->assertOk()->assertInertia(function ($page) use (&$now) {
            $now = $page->toArray()['props']['values'];

            return $page->where('can_pay', false);
        });
        foreach ([['sum', '', false], ['sum', '0', false], ['percent', '100', false], ['percent', '2.5', false], ['king', '', false], ['percent', '৩০', true], ['sum', '200', true], ['delivery', '', true]] as [$ahead, $amount, $fits]) {
            $answer = $this->actingAs($this->owner)->from($url)->post($url, ['ahead' => $ahead, 'ahead_amount' => $amount, 'seen' => $this->seen($url)] + $now);
            $fits ? $answer->assertSessionHasNoErrors()->assertRedirect() : $answer->assertSessionHasErrors($ahead === 'king' ? 'ahead' : 'ahead_amount');
        }
        $this->enter();
        self::assertSame(['delivery', null], [ShopFront::mine()->ahead, ShopFront::mine()->ahead_amount]);
    }

    /** What the page would send back to show that nobody changed the settings meanwhile. */
    private function seen(string $url): string
    {
        $seen = '';
        $this->actingAs($this->owner)->get($url)->assertInertia(function ($page) use (&$seen) {
            $seen = (string) $page->toArray()['props']['values']['seen'];

            return $page;
        });

        return $seen;
    }

    public function test_asking_again_after_a_part_was_paid_asks_for_the_rest_only(): void
    {
        $this->number();
        $order = $this->written();
        ShopFront::mine()->update(['ahead' => 'sum', 'ahead_amount' => 20000]);
        app(TakePayment::class)($order->id, 5000, 'cash', null, (string) Str::uuid());
        $this->actingAs($this->owner)->post("/s/{$this->shop->slug}/orders/$order->id/happened", ['what' => 'asked'])->assertRedirect();
        $this->enter();
        self::assertSame(20000, $order->refresh()->asked_advance);
        $this->get(Hosts::url($this->shop->address(), "/o/$order->token"))->assertSee('150')->assertDontSee('BDT 100 ');
    }
}
