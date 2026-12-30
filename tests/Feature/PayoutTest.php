<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Couriers\Actions\StartParcel;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Actions\WriteOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\StaffOrder;
use App\Modules\Payouts\Dues;
use App\Modules\Payouts\Models\Payout;
use App\Modules\Payouts\Models\PayoutLine;
use App\Modules\Payouts\Reading;
use App\Modules\Profit\Facts;
use App\Modules\Profit\Models\OrderCost;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Tenancy\Tenant;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class PayoutTest extends TestCase
{
    private const HEAD = 'Consignment ID,Merchant Order ID,Collected Amount,Delivery Fee,COD Fee,Payout';

    private User $owner;

    private Shop $shop;

    private int $saree;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->person();
        $this->shop = $this->shop($this->owner);
        $this->enter();
        $product = Product::query()->create(['name' => 'Saree', 'status' => 'live']);
        $this->saree = Variant::query()->create(['product_id' => $product->id, 'price' => 185000])->id;
        app(StockBook::class)->move($this->saree, Kind::Opening, 100, 120000);
    }

    private function enter(): void
    {
        app(Tenant::class)->actAs($this->owner->id);
        app(Tenant::class)->enter($this->shop);
    }

    /** An order of 1,920 taka with a parcel whose code is known, up to where it has come. */
    private function parcel(string $code, OrderState $to = OrderState::Delivered, ?int $charge = 13000): Order
    {
        $order = app(WriteOrder::class)->take(
            new StaffOrder(new Buyer('Labonee', '+8801819336200', 'House 14', 'dhaka'), Basket::of([$this->saree => 1]), 7000, 0, 192000), 'hand', (string) Str::uuid(),
        );
        foreach ([OrderState::Confirmed, OrderState::Packed] as $step) {
            $order = app(MoveOrder::class)($order->id, $step, $order->version, true);
        }
        app(StartParcel::class)->byHand($order->id, $order->version, 'Pathao', $code);
        $order->refresh();
        foreach (array_filter([$order->state === OrderState::Sent ? null : OrderState::Sent, $to === OrderState::Sent ? null : $to]) as $step) {
            $order = app(MoveOrder::class)($order->id, $step, $order->version, true);
        }
        if ($charge !== null) {
            OrderCost::query()->create(['order_id' => $order->id, 'source' => 'person', 'amount' => $charge]);
        }

        return $order;
    }

    /** @return TestResponse<Response> */
    private function send(string $file, string $reference = 'P-1', string $received = '1790', string $name = 'pay.csv'): TestResponse
    {
        return $this->actingAs($this->owner)->post('/s/rongdhonu/payouts', [
            'courier' => 'pathao', 'reference' => $reference, 'day' => now('Asia/Dhaka')->toDateString(), 'received' => $received, 'file' => UploadedFile::fake()->createWithContent($name, $file),
        ]);
    }

    /** @return array<string, mixed> what the page of the newest payment shows */
    private function seen(): array
    {
        $this->enter();
        $id = Payout::query()->max('id');
        $page = $this->actingAs($this->owner)->get("/s/rongdhonu/payouts/$id")->assertOk();
        $this->enter();

        return $page->inertiaProps('payout');
    }

    private function close(): void
    {
        $seen = $this->seen();
        $this->actingAs($this->owner)->post("/s/rongdhonu/payouts/{$seen['id']}/close", ['seen' => $seen['seen']])->assertSessionHasNoErrors();
        $this->enter();
    }

    private function owed(): int
    {
        return array_sum(array_column(app(Dues::class)->all(), 'owed'));
    }

    public function test_three_planted_faults_are_found_and_nothing_else(): void
    {
        foreach (range(1, 14) as $i) {
            $this->parcel("DP$i");
        }
        $this->parcel('ON-ITS-WAY', OrderState::Sent);
        $this->parcel('CAME-BACK', OrderState::Returned, 6500);
        // Two are left out and one was charged 110 more. The parcel that came back costs 65, as agreed.
        $lines = array_map(fn (int $i) => "DP$i,,\"1,920.00\",".($i === 9 ? '220,20,1680' : '110,20,1790'), array_diff(range(1, 14), [4, 7]));
        $total = 11 * 1790 + 1680 - 65;
        $this->send(implode("\n", [self::HEAD, ...$lines, 'CAME-BACK,,0,65,0,-65', "Total,,,,,$total"]), received: (string) $total)->assertSessionHasNoErrors();

        $seen = $this->seen();
        $this->assertSame([['DP4', 179000], ['DP7', 179000]], array_map(fn (array $one) => [$one['code'], $one['owed']], $seen['missing']));
        $this->assertSame([['DP9', ['charge'], 11000]], array_map(fn (array $row) => [$row['code'], $row['faults'], $row['short']], $seen['wrong']));
        $this->assertSame(12, $seen['right_count']);
        $this->assertSame([$total * 100, $total * 100], [$seen['said'], $seen['sums']['paid']]);
        $this->assertSame(2 * 179000 + 11000, $seen['claim']['amount']);
        $this->assertStringContainsString('DP4', $seen['claim']['text']);
        // Nothing counts before somebody has agreed.
        $this->assertSame(14 * 179000 - 6500, $this->owed());

        $this->close();
        $this->assertSame(2 * 179000 + 11000, $this->owed());
        $this->assertSame(13, PayoutLine::query()->count());
        $this->assertNull(Payout::query()->firstOrFail()->sheet);
        $closed = $this->seen();
        $this->assertSame([['DP9', ['charge'], 11000]], array_map(fn (array $row) => [$row['code'], $row['faults'], $row['short']], $closed['wrong']));
    }

    public function test_the_charge_of_a_payment_counts_in_the_profit_until_it_is_turned_round(): void
    {
        $order = $this->parcel('A1');
        $left = fn () => app(Facts::class)->order($order->id);
        $this->assertSame([13000, 'person'], [(int) $left()?->charge, $left()?->source]);

        $this->send(self::HEAD."\nA1,,1920,220,20,1680", received: '1680');
        $this->close();
        $this->assertSame([24000, 'payout'], [(int) $left()?->charge, $left()?->source]);
        // What a person wrote stays below it and is not taken away.
        try {
            DB::transaction(fn () => DB::table('order_costs')->where('source', 'person')->delete());
            $this->fail('A written charge was taken away.');
        } catch (QueryException $e) {
            $this->assertSame('PS006', $e->getCode());
        }

        $id = Payout::query()->value('id');
        $this->actingAs($this->owner)->post("/s/rongdhonu/payouts/$id/turn", ['why' => ''])->assertSessionHasErrors('why');
        $this->actingAs($this->owner)->post("/s/rongdhonu/payouts/$id/turn", ['why' => 'Wrong month'])->assertSessionHasNoErrors();
        $this->enter();
        $this->assertSame([13000, 'person'], [(int) $left()?->charge, $left()?->source]);
        $this->assertSame(179000, $this->owed());
        // It stays to be read, and the same file may come again.
        $this->assertSame('turned', $this->seen()['state']);
        $this->send(self::HEAD."\nA1,,1920,220,20,1680", received: '1680')->assertSessionHasNoErrors();
        $this->close();
        $this->assertSame(11000, $this->owed());
    }

    public function test_what_is_let_go_becomes_a_cost_of_the_order(): void
    {
        $order = $this->parcel('A1');
        $parcel = Parcel::query()->value('id');
        $post = fn (int $seen) => $this->actingAs($this->owner)->post("/s/rongdhonu/payouts/let-go/$parcel", ['seen' => $seen, 'why' => 'They are right']);

        $this->send(self::HEAD."\nA1,,1000,130,0,870", received: '870');
        $this->assertSame(['less'], $this->seen()['wrong'][0]['faults']);
        $this->close();
        $this->assertSame(92000, $this->owed());
        $post(5)->assertSessionHasErrors('why');
        $post(92000)->assertSessionHasNoErrors();
        $post(92000)->assertSessionHasErrors('why');
        $this->enter();

        $this->assertSame(0, $this->owed());
        // Of 1,920 only 870 has come: the courier has cost 1,050.
        $this->assertSame(105000, (int) app(Facts::class)->order($order->id)?->charge);
    }

    public function test_the_same_payment_counts_once(): void
    {
        $this->parcel('A1');
        $this->parcel('A2');
        $file = self::HEAD."\nA1,,1920,110,20,1790";
        $this->send($file)->assertSessionHasNoErrors();
        $this->send($file, 'P-2')->assertSessionHasErrors('file');
        $this->send(self::HEAD."\nA2,,1920,110,20,1790", 'p-1')->assertSessionHasErrors('reference');
        $this->close();

        // The same parcel in a second payment.
        $this->send(self::HEAD."\nA1,,1920,110,20,1790\nA2,,1920,110,20,1790", 'P-2', '3580')->assertSessionHasNoErrors();
        $seen = $this->seen();
        $this->assertSame([['A1', ['twice', 'charge'], -179000]], array_map(fn (array $row) => [$row['code'], $row['faults'], $row['short']], $seen['wrong']));
        // And twice in one file.
        $this->actingAs($this->owner)->delete("/s/rongdhonu/payouts/{$seen['id']}")->assertRedirect();
        $this->enter();
        $this->send(self::HEAD."\nA2,,1920,110,20,1790\nA2,,1920,110,20,1790", 'P-3', '3580');
        $this->assertSame(['twice', 'charge'], $this->seen()['wrong'][0]['faults']);
    }

    public function test_each_kind_of_fault_has_its_name(): void
    {
        $this->parcel('WAY', OrderState::Sent);
        $this->parcel('BACK', OrderState::Returned, 6500);
        $this->parcel('LESS');
        $this->parcel('SUM');
        $this->parcel('MORE');
        $two = $this->parcel('BY-NUMBER', charge: null);
        $this->send(implode("\n", [self::HEAD, 'WAY,,1920,130,0,1790', 'BACK,,1920,130,0,1790', 'LESS,,1900,130,0,1770', 'SUM,,1920,130,0,1700', 'MORE,,2000,130,0,1870', 'STRANGE,,100,10,0,90', "OTHER-CODE,$two->number,1920,130,0,1790", ",$two->number,abc,130,0,1790"]));

        $faults = [];
        foreach ($this->seen()['wrong'] as $row) {
            $faults[$row['code'] ?? '-'] = $row['faults'];
        }
        $this->assertSame([
            'WAY' => ['on_the_way'], 'BACK' => ['came_back', 'charge'], 'LESS' => ['less'], 'SUM' => ['sum'], 'MORE' => ['more'], 'STRANGE' => ['unknown'],
            // Our number beside a code that is not ours is no pair.
            'OTHER-CODE' => ['unknown'], '-' => ['unread'],
        ], $faults);
        $id = Payout::query()->value('id');
        $this->actingAs($this->owner)->post("/s/rongdhonu/payouts/$id/close", ['seen' => $this->seen()['seen']])->assertSessionHasErrors('payout');
    }

    public function test_the_usual_fee_for_the_cash_is_no_fault_and_more_than_that_is(): void
    {
        // What the courier said when it was booked is without the fee for the cash.
        foreach (['USUAL' => 11000, 'FEE-HIGH' => 11000, 'CHARGE-HIGH' => 11000, 'CHEAPER' => 11000, 'NO-CHARGE-YET' => 11000] as $code => $charge) {
            $order = $this->parcel($code, charge: null);
            Parcel::query()->where('order_id', $order->id)->update(['charge' => $charge]);
        }
        // A person typed 110 and forgot the fee, or knew it.
        $this->parcel('TYPED', charge: 11000);
        $this->parcel('CAME-BACK', OrderState::Returned, 13000);
        $this->send(implode("\n", [self::HEAD, 'USUAL,,1920,110,19.20,1790.80', 'FEE-HIGH,,1920,110,60,1750', 'CHARGE-HIGH,,1920,200,19.20,1700.80', 'CHEAPER,,1920,60,0,1860', 'NO-CHARGE-YET,,1920,0,0,1920', 'TYPED,,1920,110,19.20,1790.80', 'CAME-BACK,,0,65,0,-65']));
        $seen = $this->seen();
        // 1 of 100 is 19.20, and up to the next whole taka is usual.
        $this->assertSame([['FEE-HIGH', ['charge'], 4000, 13000], ['CHARGE-HIGH', ['charge'], 9000, 12920]], array_map(fn (array $row) => [$row['code'], $row['faults'], $row['short'], $row['due']], $seen['wrong']));

        $this->close();
        // What went as usual is even, also where the courier took less. The charge that is not taken yet will still come.
        $this->assertSame(4000 + 9000 - 11000, $this->owed());
        $this->assertSame([4000, 9000], array_column($this->seen()['wrong'], 'short'));
        $this->send(self::HEAD."\nNO-CHARGE-YET,,0,110,0,-110", 'P-2', '0');
        $this->assertSame([], $this->seen()['wrong']);
    }

    public function test_a_file_with_other_headings_is_asked_about_once(): void
    {
        $this->parcel('A1');
        $this->parcel('A2');
        $file = "Steady Courier Ltd\n\nParcel,Got from buyer,We keep,For you\nA1,1920,130,1790\n";
        $this->send($file)->assertSessionHasNoErrors();
        $seen = $this->seen();
        $this->assertFalse($seen['enough']);
        $this->assertSame(['Parcel', 'Got from buyer', 'We keep', 'For you'], $seen['headings']);

        $say = fn (array $columns) => $this->actingAs($this->owner)->post("/s/rongdhonu/payouts/{$seen['id']}/columns", ['columns' => $columns]);
        $say(['code' => 'Parcel'])->assertSessionHasErrors('columns');
        $say(['code' => 'Parcel', 'paid' => 'We keep', 'charge' => 'We keep'])->assertSessionHasErrors('columns');
        $say(['code' => 'Parcel', 'collected' => 'Got from buyer', 'charge' => 'We keep', 'paid' => 'For you'])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->seen()['right_count']);
        $this->close();

        // Next time it is known.
        $this->send(str_replace('A1', 'A2', $file), 'P-2');
        $this->assertTrue($this->seen()['enough']);
    }

    public function test_amounts_and_lines_are_read_as_people_write_them(): void
    {
        foreach (['1,850.00' => 185000, '৳ ১৮৫০' => 185000, 'BDT 21.3325' => 2133, '(130)' => -13000, '-130' => -13000, '' => 0, '-' => 0, '1850/-' => 185000, '1,78,559.61' => 17855961, 'abc' => null, '1.2.3' => null, '12,50' => null, '1.92E+3' => null] as $text => $amount) {
            $this->assertSame($amount, Reading::amount((string) $text), (string) $text);
        }

        $sheet = [['ট্র্যাকিং কোড', 'আদায় (৳)', 'চার্জ', 'পেমেন্ট'], ['', '', '', ''], ['a1', '১,৯২০', '-১৩০', '1790'], ['', '10', '5', '5'], ['', '', '', '1795']];
        $read = Reading::of($sheet);
        $this->assertTrue($read->isEnough());
        ['rows' => $rows, 'total' => $total] = $read->rows();
        // Money without a name is a line of its own; the sum at the end is not.
        $this->assertSame([['a1', 192000, 13000, 179000], ['', 1000, 500, 500]], array_map(fn ($row) => [$row->code, $row->collected, $row->charge, $row->paid], $rows));
        $this->assertSame(179500, $total);

        // Two of the three amounts give the third.
        foreach ([['collected', 'charge'], ['collected', 'payout'], ['charge', 'payout']] as $names) {
            $values = ['collected' => '1920', 'charge' => '130', 'payout' => '1790'];
            $row = Reading::of([['Tracking ID', ...$names], ['a1', ...array_map(fn (string $name) => $values[$name], $names)]])->rows()['rows'][0];
            $this->assertSame([192000, 13000, 179000], [$row->collected, $row->charge, $row->paid]);
        }
    }

    public function test_a_page_that_is_old_does_not_count_a_payment(): void
    {
        $order = $this->parcel('A1', OrderState::Sent);
        $this->send(self::HEAD."\nA1,,1920,110,20,1790");
        $seen = $this->seen();
        app(MoveOrder::class)($order->id, OrderState::Delivered, $order->refresh()->version);
        $this->actingAs($this->owner)->post("/s/rongdhonu/payouts/{$seen['id']}/close", ['seen' => $seen['seen']])->assertSessionHasErrors('payout');
        $this->enter();
        $this->assertSame(0, PayoutLine::query()->count());
        $this->close();
        $this->assertSame(0, $this->owed());
        $this->actingAs($this->owner)->post("/s/rongdhonu/payouts/{$seen['id']}/close", ['seen' => 'x'])->assertSessionHasErrors('payout');
    }

    public function test_the_database_keeps_a_closed_payment(): void
    {
        $this->parcel('A1');
        $this->send(self::HEAD."\nA1,,1920,110,20,1790");
        $this->close();
        $one = Payout::query()->firstOrFail();
        $no = function (Closure $try): void {
            try {
                DB::transaction(function () use ($try): void {
                    $try();
                });
                $this->fail('The database said yes');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        };
        $no(fn () => $one->update(['received' => 5]));
        $no(fn () => $one->delete());
        $no(fn () => $one->update(['state' => 'open']));
        $no(fn () => PayoutLine::query()->create(['payout_id' => $one->id, 'place' => 9, 'collected' => 0, 'charge' => 0, 'fee' => 0, 'paid' => 0, 'faults' => []]));
        $no(fn () => PayoutLine::query()->update(['paid' => 1]));
        $no(fn () => PayoutLine::query()->delete());
    }

    public function test_only_for_those_who_match_the_couriers_money_and_only_their_shop(): void
    {
        $this->parcel('A1');
        $this->send(self::HEAD."\nA1,,1920,110,20,1790");
        $id = $this->seen()['id'];
        foreach ([[Role::Accounts, true, '3'], [Role::Packer, false, '4'], [Role::OrderStaff, false, '5']] as [$role, $may, $end]) {
            $user = $this->person("+880171200000$end", "P$end");
            $this->seat($this->shop, $user, $role);
            foreach (['payouts', "payouts/$id", 'payouts/new', 'payouts/owed?courier=pathao'] as $page) {
                $answer = $this->actingAs($user)->get("/s/rongdhonu/$page");
                $may ? $answer->assertOk() : $answer->assertForbidden();
            }
        }
        // The person who does the accounts does not open orders, so there is no way to one.
        $books = User::query()->where('phone', '+8801712000003')->firstOrFail();
        $this->actingAs($books)->get("/s/rongdhonu/payouts/$id")->assertInertia(fn (AssertableInertia $at) => $at->where('payout.right.0.parcel.order', null));

        $other = $this->person('+8801712000009', 'Mitu');
        $this->shop($other, 'other');
        $this->actingAs($other)->get("/s/other/payouts/$id")->assertNotFound();
        $this->actingAs($other)->post("/s/other/payouts/$id/close", ['seen' => 'x'])->assertNotFound();
        $this->actingAs($other)->post('/s/other/payouts', ['courier' => 'pathao', 'reference' => 'X', 'day' => now('Asia/Dhaka')->toDateString(), 'received' => '1', 'file' => UploadedFile::fake()->createWithContent('a.csv', self::HEAD."\nA1,,1920,110,20,1790")])->assertSessionHasNoErrors();
        $made = app(Tenant::class)->run(Shop::query()->where('slug', 'other')->firstOrFail(), fn () => Payout::query()->value('id'));
        $this->actingAs($other)->get("/s/other/payouts/$made")->assertInertia(fn (AssertableInertia $at) => $at->where('payout.wrong.0.faults', ['unknown'])->where('payout.wrong.0.parcel', null));
    }
}
