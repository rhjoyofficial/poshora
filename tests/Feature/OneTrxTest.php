<?php

namespace Tests\Feature;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Actions\TakePayment;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderPayment;
use App\Modules\Orders\OrderRefused;
use App\Modules\Payments\Actions\ClaimPaid;
use App\Modules\Payments\Actions\DecideClaim;
use App\Modules\Payments\Http\ClaimBox;
use App\Modules\Payments\Models\PayClaim;
use App\Modules\Payments\Models\PayNumber;
use App\Modules\Payments\PayRefused;
use App\Modules\Payments\Trx;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Hosts;
use App\Support\Tenancy\Tenant;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\PlanCase;

/** One transaction is one payment, wherever it was said and however it was written. */
final class OneTrxTest extends PlanCase
{
    private const TO = '01712000001';

    private const TRX = '9J70KQ2M5T';

    private string $home = '';

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['bkash', 'nagad'] as $how) {
            PayNumber::query()->create(['how' => $how, 'kind' => 'personal', 'number' => self::TO]);
        }
        $this->home = url("/s/{$this->shop->slug}");
    }

    private function claim(Order $order, string $how = 'bkash', int $amount = 57000, string $trx = self::TRX): PayClaim
    {
        return app(ClaimPaid::class)($order->id, $how, self::TO, $amount, 0, $trx, '01812000001', (string) Str::uuid());
    }

    /** @param value-of<OrderPayment::WAYS> $how */
    private function take(Order $order, string $reference, string $how = 'bkash', bool $again = false): Order
    {
        return app(TakePayment::class)($order->id, 7000, $how, $reference, (string) Str::uuid(), again: $again);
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
     * @param  array<string, mixed>  $more
     * @return TestResponse<Response>
     */
    private function byHand(Order $order, array $more = []): TestResponse
    {
        $answer = $this->actingAs($this->owner)->post("$this->home/orders/$order->id/pay", $more + ['amount' => '70', 'how' => 'bkash', 'reference' => self::TRX, 'back' => false, 'key' => (string) Str::uuid()]);
        $this->enter();

        return $answer;
    }

    private function orderIn(Shop $shop): int
    {
        $shop->update(['status' => 'live']);
        $first = $this->saree;
        $this->saree = Variant::query()->create(['product_id' => Product::query()->create(['name' => 'Blue saree', 'status' => 'live'])->id, 'price' => 50000]);
        app(StockBook::class)->move($this->saree->id, Kind::Opening, 5);
        $order = $this->written();
        $this->saree = $first;

        return $order->id;
    }

    /** @return array<string, array{string}> */
    public static function spellings(): array
    {
        return array_map(fn (string $one) => [$one], [
            'more words' => '9J70KQ2M5T bKash, Labonee', 'words before' => 'TrxID: 9J70KQ2M5T', 'glued' => 'TrxID9J70KQ2M5T', 'with blanks and words' => 'paid 9j70 kq2m5t by labonee',
            'O for zero' => 'bkash 9J7OKQ2M5T', 'Bangla digits' => 'বিকাশ ৯J৭০KQ২M৫T', 'strokes' => '9J70-KQ2M5T (half)',
            'behind a short word' => 'Trx9J70KQ2M5T', 'behind another' => 'TID9J70KQ2M5T', 'behind a wallet' => 'nagad9J70KQ2M5T', 'before a word' => '9J70KQ2M5Tpaid', 'many pieces' => '9J 70 KQ 2M 5T nagad',
        ]);
    }

    #[DataProvider('spellings')]
    public function test_a_line_by_hand_with_more_words_is_still_the_same_money(string $reference): void
    {
        $this->take($this->written(), $reference);
        self::assertSame('used', $this->why(fn () => $this->claim($this->written())), 'claimed after it');

        $claim = $this->claim($this->written(), trx: 'AB12CD34EF');
        app(DecideClaim::class)->yes($claim->id, 57000);
        self::assertSame('used', $this->why(fn () => $this->take($this->written(), str_replace(['9J70KQ2M5T', '9j70 kq2m5t', '9J7OKQ2M5T', '৯J৭০KQ২M৫T', '9J70-KQ2M5T', '9J 70 KQ 2M 5T'], 'AB12CD34EF', $reference))), 'written after it');
    }

    /** @return array<string, array{string}> */
    public static function digitsOnly(): array
    {
        return array_map(fn (string $one) => [$one], [
            'behind an o' => 'No1001791096', 'behind an l' => 'Bill1001791096', 'before an l' => '1001791096Labonee', 'before an i' => '1001791096 in full', 'with blanks' => 'No10017 91096',
            'letters for digits' => 'rocket lOO179lO96', 'behind a word' => 'Rocket1001791096', 'Bangla digits' => 'রকেট ১০০১৭৯১০৯৬',
        ]);
    }

    #[DataProvider('digitsOnly')]
    public function test_a_number_of_digits_only_is_found_next_to_any_letter(string $reference): void
    {
        $this->take($this->written(), $reference, 'rocket');
        self::assertSame('used', $this->why(fn () => $this->claim($this->written(), trx: '1001791096')));
    }

    public function test_a_number_of_a_bank_is_long_enough_to_be_one_of_its_own(): void
    {
        self::assertNull(Trx::read('bank', 'AB-123'));
        self::assertNull(Trx::read('bank', 'A/1-23'));
        self::assertSame('FT/1234', Trx::read('bank', 'ft/1234'));
    }

    public function test_which_wallet_was_named_makes_no_difference(): void
    {
        $claim = $this->claim($this->written());
        self::assertSame('used', $this->why(fn () => $this->claim($this->written(), 'nagad')));
        app(DecideClaim::class)->yes($claim->id, 57000);
        foreach (['nagad', 'rocket', 'bank', 'cash'] as $how) {
            self::assertSame('used', $this->why(fn () => $this->take($this->written(), self::TRX, $how)), $how);
        }
    }

    public function test_names_dates_and_phone_numbers_are_no_transaction(): void
    {
        foreach (['Labonee 01812000001', '12/01/2027', 'bkash payment', 'cash', '+8801812000001', 'half', 'Tk57000', 'order-10234', '18Dec2026', '29-Dec-2026', '018-12000001', '01812-000001', '01012027', 'advance 1000', 'Mirpur10', 'paid by brother', 'Chattogram'] as $note) {
            $this->take($this->written(), $note);
            self::assertSame('went through', $this->why(fn () => $this->take($this->written(), $note)), $note);
        }
    }

    public function test_a_claim_with_the_form_key_of_another_line_can_be_accepted(): void
    {
        $order = $this->written();
        $claim = $this->claim($order, trx: 'AB12CD34EF');
        app(TakePayment::class)($order->id, 7000, 'nagad', 'FIRST12345', $claim->once_key);
        self::assertSame(0, app(DecideClaim::class)->yes($claim->id, 50000));
        self::assertSame(['yes', 57000], [$claim->refresh()->state, $order->refresh()->paid]);
        self::assertSame('decided', $this->why(fn () => app(DecideClaim::class)->yes($claim->id, 50000)));
        self::assertSame(1, OrderPayment::query()->where('claim_id', $claim->id)->count());
    }

    public function test_the_same_number_by_hand_twice_has_to_be_meant(): void
    {
        [$one, $two] = [$this->written(), $this->written()];
        $this->byHand($one)->assertRedirect()->assertSessionHasNoErrors();
        $this->byHand($two, ['reference' => 'bkash 9j70kq2m5t'])->assertRedirect()->assertSessionHasErrors(['again' => __('payments.again.other', ['number' => $one->number])]);
        $this->byHand($one)->assertRedirect()->assertSessionHasErrors(['again' => __('payments.again.same')]);
        self::assertSame([7000, 0], [$one->refresh()->paid, $two->refresh()->paid]);

        $this->byHand($two, ['again' => true])->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame([7000, true], [$two->refresh()->paid, OrderPayment::query()->where('order_id', $two->id)->firstOrFail()->again]);
        // To be meant is no way around money that has been counted as a claim.
        $claim = $this->claim($this->written(), trx: 'AB12CD34EF');
        app(DecideClaim::class)->yes($claim->id, 57000);
        $this->byHand($two, ['again' => true, 'reference' => 'AB12CD34EF'])->assertRedirect()->assertSessionHasErrors('amount');
    }

    /** @return array<string, array{string, string}> */
    public static function twice(): array
    {
        return [
            'eight digits' => ['71234567', '71234567'], 'letters only' => ['CKLMNPQRST', 'CKLMNPQRST'], 'blanks in the second' => ['9J70KQ2M5T', '9J70 KQ2M5T'], 'blanks in the first' => ['9J70 KQ2M5T', '9J70KQ2M5T'],
            'a wallet and a stroke' => ['9J70KQ2M5T', 'bKash-9J70KQ2M5T'], 'a wallet and a point' => ['9J70KQ2M5T', 'Nagad.9J70KQ2M5T'], 'a sign' => ['9J70KQ2M5T', 'Trx#9J70KQ2M5T'],
            'of a bank' => ['FT/26-1229/001', 'FT 26 1229 001'], 'glued' => ['nagad71234567', '71234567 Labonee'], 'letters and two digits' => ['AMHVBF08', 'AMHVBF08'],
        ];
    }

    #[DataProvider('twice')]
    public function test_a_number_by_hand_twice_is_asked_about_however_it_is_written(string $first, string $second): void
    {
        $this->take($this->written(), $first);
        self::assertSame('written', $this->why(fn () => $this->take($this->written(), $second)));
        self::assertSame('went through', $this->why(fn () => $this->take($this->written(), $second, again: true)));
    }

    public function test_waiting_for_the_owners_lock_is_always_a_step_of_its_own(): void
    {
        // A question that waits in the same step still sees what was there before the wait, and money counts twice. Only two at the same moment show it.
        $found = DB::select("select proname, prosrc from pg_proc where prosrc like '%hold_money(%' and proname <> 'hold_money'");
        self::assertCount(4, $found);
        foreach ($found as $one) {
            self::assertSame(substr_count($one->prosrc, 'hold_money('), preg_match_all('/(?:PERFORM |:= )public\.hold_money\(NEW\.shop_id\);/', $one->prosrc), $one->proname);
        }
    }

    public function test_a_piece_of_a_longer_number_is_another_number(): void
    {
        $this->take($this->written(), 'Labonee 01712345678', 'nagad');
        $claim = $this->claim($this->written(), 'nagad', trx: '12345678');
        self::assertSame('waiting', $claim->refresh()->state);
        $this->take($this->written(), 'rocket 1234567890');
        self::assertSame('went through', $this->why(fn () => $this->take($this->written(), '234567890')));
    }

    public function test_money_that_was_sent_back_is_asked_about(): void
    {
        $order = $this->written();
        app(DecideClaim::class)->no($this->claim($order)->id, 'went_back');
        $this->byHand($order, ['reference' => 'bKash 9J70 KQ2M5T'])->assertRedirect()->assertSessionHasErrors(['again' => __('payments.again.went_back')]);
        $this->byHand($order, ['again' => true])->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame(7000, $order->refresh()->paid);
    }

    public function test_another_shop_of_the_same_owner_is_looked_at_as_well(): void
    {
        $this->take($this->written(), self::TRX);
        $claim = $this->claim($this->written(), trx: 'AB12CD34EF');
        app(DecideClaim::class)->yes($claim->id, 57000);
        $second = $this->shop($this->owner, 'second');
        $there = app(Tenant::class)->run($second, fn () => $this->orderIn($second));
        $said = fn (string $trx) => fn () => app(Tenant::class)->run($second, fn () => OrderRefused::whenWithCourier(fn () => DB::transaction(fn () => OrderPayment::query()->create([
            'order_id' => $there, 'once_key' => (string) Str::uuid(), 'amount' => 7000, 'how' => 'bkash', 'reference' => $trx, 'by_name' => 'Joya']))));
        self::assertSame(['written', 'used', 'went through'], [$this->why($said(self::TRX)), $this->why($said('bKash AB12CD34EF')), $this->why($said('NEW1234567'))]);
    }

    public function test_writing_it_down_is_the_answer_to_the_buyer(): void
    {
        $order = $this->written();
        $claim = $this->claim($order, amount: 7000);
        $this->byHand($order, ['reference' => 'bKash 9J70 KQ2M5T'])->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame(['no', 'written', 7000], [$claim->refresh()->state, $claim->reason, $order->refresh()->paid]);

        // Other money on the same order answers nothing.
        $claim = $this->claim($order, trx: 'AB12CD34EF', amount: 7000);
        $this->byHand($order, ['reference' => 'CASH77661'])->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame('waiting', $claim->refresh()->state);
    }

    public function test_a_key_that_stands_at_other_money_is_no_second_press(): void
    {
        [$one, $two] = [$this->written(), $this->written()];
        $key = (string) Str::uuid();
        app(TakePayment::class)($one->id, 7000, 'cash', null, $key);
        app(TakePayment::class)($one->id, 7000, 'cash', null, $key);
        self::assertSame(7000, $one->refresh()->paid);
        self::assertSame('payment', $this->why(fn () => app(TakePayment::class)($two->id, 7000, 'cash', null, $key)));

        // A buyer knows the key of their claim. Somebody used it for a line by hand: the claim is not paid by that, and it is not stuck either.
        $claim = $this->claim($two);
        app(TakePayment::class)($two->id, 100, 'cash', null, $claim->once_key);
        self::assertSame(['waiting', 100], [$claim->refresh()->state, $two->refresh()->paid]);
        self::assertSame(100, app(DecideClaim::class)->yes($claim->id, 57000));
        self::assertSame(['yes', 57000], [$claim->refresh()->state, $two->refresh()->paid]);
    }

    public function test_a_parcel_of_the_own_rider_waits_for_the_answer_too(): void
    {
        $order = $this->written();
        $move = fn (OrderState $to) => app(MoveOrder::class)($order->id, $to, $order->refresh()->version, true);
        $move(OrderState::Confirmed);
        $move(OrderState::Packed);
        $claim = $this->claim($order);
        self::assertSame('claim', $this->why(fn () => $move(OrderState::Sent)));
        app(DecideClaim::class)->no($claim->id, 'not_come');
        self::assertSame('went through', $this->why(fn () => $move(OrderState::Sent)));
    }

    public function test_the_buyer_reads_only_what_is_true(): void
    {
        // When somebody has answered comes from the database, which knows no other clock than the true one.
        Carbon::setTestNow();
        $order = $this->written();
        $page = function () use ($order): TestResponse {
            $answer = $this->get(Hosts::url($this->shop->address(), "/o/$order->token"))->assertOk();
            $this->enter();

            return $answer;
        };
        $claim = $this->claim($order);
        // Whoever gets to see this page gets no number to use for another order.
        $page()->assertSee('2M5T')->assertDontSee(self::TRX);
        app(DecideClaim::class)->no($claim->id, 'written');
        $page()->assertDontSee(__('shopfront.by_hand.said.written')[0])->assertDontSee(__('shopfront.by_hand.said.yes', ['amount' => '570'])[0]);
        $this->take($order, 'something else');
        $page()->assertSee(__('shopfront.by_hand.said.written')[0])->assertDontSee(__('shopfront.by_hand.said.yes', ['amount' => '570'])[0]);

        $order = $this->written();
        app(DecideClaim::class)->yes($this->claim($order, trx: 'AB12CD34EF')->id, 57000);
        $page = fn () => tap($this->get(Hosts::url($this->shop->address(), "/o/$order->token"))->assertOk(), fn () => $this->enter());
        $page()->assertSee(__('shopfront.by_hand.said.yes', ['amount' => '570'])[0]);
        app(TakePayment::class)($order->id, -57000, 'bkash', null, (string) Str::uuid());
        $page()->assertDontSee(__('shopfront.by_hand.said.yes', ['amount' => '570'])[0]);
    }

    public function test_who_wants_all_of_it_first_does_not_send_the_buyer_to_the_rider(): void
    {
        ShopFront::mine()->update(['ahead' => 'all', 'ahead_amount' => null]);
        $order = $this->written();
        $order->update(['asked_advance' => $order->total]);
        $all = __('shopfront.bkash.asked', ['amount' => '570']);
        $this->get(Hosts::url($this->shop->address(), "/o/$order->token"))->assertOk()
            ->assertSee($all)->assertDontSee(__('shopfront.bkash.or'))->assertDontSee(__('shopfront.track.pay'));
        $this->enter();
        $order->update(['asked_advance' => 7000]);
        $this->get(Hosts::url($this->shop->address(), "/o/$order->token"))->assertOk()
            ->assertSee(__('shopfront.bkash.asked', ['amount' => '70']))->assertSee(__('shopfront.bkash.rest'))->assertSeeInOrder([__('shopfront.track.pay'), '৳ 500'])->assertDontSee('৳ 570');
    }

    public function test_what_came_too_much_stays_in_sight(): void
    {
        $order = $this->written();
        self::assertSame(3000, app(DecideClaim::class)->yes($this->claim($order)->id, 60000));
        self::assertSame([[3000, 'yes']], array_map(fn (array $row) => [$row['over'], $row['state']], ClaimBox::of($order->refresh())));
    }

    public function test_a_number_of_letters_only_and_the_number_of_a_phone(): void
    {
        self::assertSame(['ABCDEFGHJK', null, 'ABCDEFGH', null, null], [
            Trx::read('bkash', 'abcdefghjk'), Trx::read('bkash', 'received'), Trx::read('nagad', 'ABCDEFGH'), Trx::read('rocket', 'ABCDEFGHJK'), Trx::read('bkash', '01812-000001'),
        ]);
    }
}
