<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Couriers\Actions\KeepAnswer;
use App\Modules\Couriers\Actions\StartParcel;
use App\Modules\Couriers\Enums\Phase;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Couriers\ParcelRefused;
use App\Modules\Couriers\Said;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Actions\WriteOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\StaffOrder;
use App\Modules\Payouts\Books;
use App\Modules\Payouts\Dues;
use App\Modules\Payouts\Known;
use App\Modules\Payouts\Models\Payout;
use App\Modules\Payouts\Models\PayoutLine;
use App\Modules\Payouts\Reading;
use App\Modules\Profit\Actions\TypeCharge;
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
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row as SheetRow;
use OpenSpout\Writer\XLSX\Writer;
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

    /** An order of 1,920 taka with a parcel whose code is known, up to where it has come. Without a step it waits in the shop. */
    private function parcel(string $code, ?OrderState $to = OrderState::Delivered, ?int $charge = 13000, string $courier = 'Pathao'): Order
    {
        $order = app(WriteOrder::class)->take(
            new StaffOrder(new Buyer('Labonee', '+8801819336200', 'House 14', 'dhaka'), Basket::of([$this->saree => 1]), 7000, 0, 192000), 'hand', (string) Str::uuid(),
        );
        foreach ([OrderState::Confirmed, OrderState::Packed] as $step) {
            $order = app(MoveOrder::class)($order->id, $step, $order->version, true);
        }
        app(StartParcel::class)->byHand($order->id, $order->version, $courier, $code);
        $order->refresh();
        foreach ($to === null ? [] : array_filter([$order->state === OrderState::Sent ? null : OrderState::Sent, $to === OrderState::Sent ? null : $to]) as $step) {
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
        $this->assertSumsAgree();

        return array_sum(array_column(app(Dues::class)->all(), 'owed'));
    }

    /** The database adds up what nobody has touched. It has to say the same as going through the parcels one by one. */
    private function assertSumsAgree(): void
    {
        $books = app(Books::class);
        $slow = [];
        foreach ($books->open() as $one) {
            $row = $slow[mb_strtolower($one->courier)] ?? ['owed' => 0, 'parcels' => 0, 'take_off' => 0, 'unsaid' => 0, 'oldest' => null, 'late' => 0];
            $row['owed'] += $one->owed();
            $row['take_off'] -= $one->refused ? $one->owed() : 0;
            $row['unsaid'] += $one->agreed === null && $one->lines === 0 ? 1 : 0;
            if ($one->reached && $one->owed() > 0) {
                $row['parcels']++;
                $row['oldest'] = max($row['oldest'] ?? 0, Dues::days($one));
                $row['late'] += Dues::days($one) > 7 ? $one->owed() : 0;
            }
            $slow[mb_strtolower($one->courier)] = $row;
        }
        $fast = array_map(fn (array $row) => array_intersect_key($row, $slow[$row['courier']] ?? ['owed' => 0]), array_column(app(Dues::class)->all(), null, 'courier'));
        ksort($slow);
        ksort($fast);
        $this->assertEquals($slow, $fast);
        foreach (array_keys($slow) as $courier) {
            $one = [...$books->touched((string) $courier), ...$books->firstUntouched((string) $courier, 1000)];
            $this->assertEqualsCanonicalizing(array_keys($books->open((string) $courier)), array_map(fn (Known $known) => $known->id, $one));
        }
    }

    public function test_sums_of_parcels_nobody_has_touched_are_right_for_each_courier(): void
    {
        $this->parcel('L-1');
        $this->parcel('L-2', OrderState::Delivered, null);
        $this->parcel('L-3', OrderState::Returned);
        $this->parcel('L-4', OrderState::Sent);
        $this->parcel('L-5', courier: 'Steadfast');
        $paid = $this->parcel('L-6');
        $this->send(self::HEAD."\nL-6,{$paid->number},1920,130,0,1790\n");
        $this->close();
        $this->assertNotSame(0, $this->owed());
        $this->assertSame([0, 0], array_column(app(Dues::class)->all(), 'late'), 'nothing of today is late');
        // The database writes the day of delivery by its own clock, so the days go by here.
        $this->travel(9)->days();
        $this->assertSumsAgree();
        $all = array_column(app(Dues::class)->all(), null, 'courier');
        $this->assertSame([179000, 1, 9], [$all['steadfast']['owed'], $all['steadfast']['parcels'], $all['steadfast']['oldest']]);
        $this->assertSame([2, 1, 13000, 179000 + 192000], [$all['pathao']['parcels'], $all['pathao']['unsaid'], $all['pathao']['take_off'], $all['pathao']['late']]);

        $page = $this->actingAs($this->owner)->get('/s/rongdhonu/payouts/owed?courier=Pathao')->assertOk()->inertiaProps('dues');
        $this->enter();
        $this->assertSame($all['pathao']['owed'], $page['owed']);
        $this->assertSame([0, 3], [$page['more'], count($page['rows'])]);
        $this->assertSame(9, $page['rows'][0]['days'], 'the longest waiting one stands first');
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

    private function charge(Order $order): ?int
    {
        $charge = app(Facts::class)->order($order->id)?->charge;

        return $charge === null ? null : (int) $charge;
    }

    /**
     * Sends a payment of these lines, counts it, and gives the faults it had.
     *
     * @return list<list<string>>
     */
    private function pay(string $lines, string $head = self::HEAD): array
    {
        static $sent = 0;
        $this->send("$head\n$lines", 'N-'.++$sent, '0')->assertSessionHasNoErrors();
        $wrong = $this->seen()['wrong'];
        $this->close();

        return array_column($wrong, 'faults');
    }

    private function letGo(Order $order, int $seen): void
    {
        $parcel = Parcel::query()->where('order_id', $order->id)->latest('id')->value('id');
        $this->actingAs($this->owner)->post("/s/rongdhonu/payouts/let-go/$parcel", ['seen' => $seen, 'why' => 'They will not pay'])->assertSessionHasNoErrors();
        $this->enter();
    }

    private function turn(): void
    {
        $id = Payout::query()->where('state', 'closed')->max('id');
        $this->actingAs($this->owner)->post("/s/rongdhonu/payouts/$id/turn", ['why' => 'Wrong'])->assertSessionHasNoErrors();
        $this->enter();
    }

    public function test_a_charge_that_is_given_back_leaves_the_profit(): void
    {
        $short = 'Consignment ID,Collected Amount,Delivery Fee';
        foreach (['A1' => [self::HEAD, 'A1,,1920,220,20,1680', 'A1,,0,-110,0,110'], 'A2' => [self::HEAD, 'A2,,1920,220,20,1680', 'A2,,0,0,0,110'], 'A3' => [$short, 'A3,1920,240', 'A3,0,-110']] as $code => [$head, $first, $back]) {
            $order = $this->parcel($code);
            $this->assertSame([['charge']], $this->pay($first, $head), $code);
            // Until it comes back it is gone.
            $this->assertSame([24000, 11000], [$this->charge($order), $this->owed()], $code);
            $this->pay($back, $head);
            $this->assertSame([13000, 0], [$this->charge($order), $this->owed()], $code);
        }
    }

    public function test_a_file_that_writes_charges_with_a_minus_is_read_the_same(): void
    {
        $head = ['Tracking ID', 'Collected', 'Delivery Charge'];
        $read = fn (array $rows, array $head) => array_map(fn ($row) => [$row->collected, $row->charge, $row->paid], Reading::of(array_values([$head, ...$rows]))->rows()['rows']);
        // All with a minus: the parcel that came back has cost 65.
        $this->assertSame([[192000, 13000, 179000], [0, 6500, -6500]], $read([['a1', '1920', '-130'], ['a2', '0', '-65']], $head));
        // Without a minus elsewhere, the one with a minus is money that comes back.
        $this->assertSame([[192000, 13000, 179000], [0, -6500, 6500]], $read([['a1', '1920', '130'], ['a2', '0', '-65']], $head));
        // What was paid says it best.
        $this->assertSame([[0, 6500, -6500], [0, -11000, 11000]], $read([['a1', '0', '-65', '-65'], ['a2', '0', '-110', '110']], [...$head, 'Payout']));
    }

    public function test_a_file_of_returns_with_a_minus_is_full_of_charges(): void
    {
        foreach (['R1' => ['Tracking ID,Collected,Delivery Charge', 'R1,0,-65'], 'R2' => ['Tracking ID,Return Charge,Payout', 'R2,-65,-65']] as $code => [$head, $line]) {
            $order = $this->parcel($code, OrderState::Returned, 6500);
            $this->assertSame([], $this->pay($line, $head));
            $this->assertSame([6500, 0], [$this->charge($order), $this->owed()], $code);
        }
    }

    public function test_a_payment_without_a_charge_leaves_the_known_charge(): void
    {
        $order = $this->parcel('A1', charge: 11000);
        $this->assertSame([], $this->pay('A1,,1920,0,0,1920'));
        $this->assertSame([11000, -11000], [$this->charge($order), $this->owed()]);
        $this->pay('A1,,0,110,0,-110');
        $this->assertSame([11000, 0], [$this->charge($order), $this->owed()]);
    }

    public function test_the_fee_for_the_cash_alone_is_no_charge_for_the_way(): void
    {
        $order = $this->parcel('A1', charge: null);
        Parcel::query()->where('order_id', $order->id)->update(['charge' => 11000]);
        $typed = $this->parcel('A2', charge: 13000);
        $this->assertSame([], $this->pay("A1,,1920,0,19.20,1900.80\nA2,,1920,0,19.20,1900.80"));
        // The shop's own word has the fee in it, the courier's has not.
        $this->assertSame([12920, 13000, -11000 - 11080], [$this->charge($order), $this->charge($typed), $this->owed()]);
        $this->pay("A1,,0,110,0,-110\nA2,,0,110,0,-110");
        $this->assertSame([12920, 12920, 0], [$this->charge($order), $this->charge($typed), $this->owed()]);
    }

    public function test_a_charge_the_courier_tells_after_the_payment_reaches_the_profit(): void
    {
        $order = $this->parcel('A1', charge: null);
        Parcel::query()->where('order_id', $order->id)->update(['charge' => 11000]);
        $this->pay('A1,,1920,0,0,1920');
        $this->assertSame(11000, $this->charge($order));
        $parcel = Parcel::query()->where('order_id', $order->id)->sole();
        app(KeepAnswer::class)->said($parcel->id, new Said('Delivered', Phase::Delivered, null, 'A1', 13000), now()->addMinute());
        $this->assertSame([13000, -13000], [$this->charge($order), $this->owed()]);
    }

    public function test_an_order_cancelled_after_its_payment_stays_in_the_dues(): void
    {
        $order = $this->parcel('A1', null, null);
        $this->assertSame([['on_the_way']], $this->pay('A1,,1920,130,0,1790'));
        app(MoveOrder::class)($order->id, OrderState::Cancelled, $order->refresh()->version, true);
        $this->assertSame('cancelled', Parcel::query()->where('order_id', $order->id)->value('state'));
        $this->assertSame([13000, -192000], [$this->charge($order), $this->owed()]);
    }

    public function test_let_go_covers_only_what_is_still_missing(): void
    {
        $first = $this->parcel('A1');
        $this->parcel('A2');
        $this->letGo($first, 179000);
        $this->assertSame([192000, 179000], [$this->charge($first), $this->owed()]);
        // It comes after all: nothing of it hides what is due for the other one.
        $this->pay('A1,,1920,130,0,1790');
        $this->assertSame([13000, 179000], [$this->charge($first), $this->owed()]);
        $this->turn();
        $this->assertSame([192000, 179000], [$this->charge($first), $this->owed()]);

        $part = $this->parcel('A3');
        $this->pay('A3,,1000,130,0,870');
        $this->letGo($part, 92000);
        $this->assertSame(105000, $this->charge($part));
        $this->turn();
        // 870 is open again and is no cost. The 920 stays one.
        $this->assertSame([105000, 179000 + 87000], [$this->charge($part), $this->owed()]);
    }

    public function test_a_courier_is_not_credited_with_more_than_it_took(): void
    {
        foreach (['A1' => 16500, 'A2' => 11000] as $code => $said) {
            $order = $this->parcel($code, $code === 'A1' ? OrderState::Delivered : OrderState::Returned, null);
            Parcel::query()->where('order_id', $order->id)->update(['charge' => $said]);
        }
        $this->assertSame([['came_back']], $this->pay("A1,,1920,123.45,50,1746.55\nA2,,1920,65,50,1805"));
        // Only the money of the parcel that never arrived is too much.
        $this->assertSame(-192000, $this->owed());
    }

    public function test_an_order_with_two_parcels_keeps_both_charges(): void
    {
        foreach (['one after the other', 'in one file'] as $i => $way) {
            [$a, $b] = ["A$i", "B$i"];
            $order = $this->parcel($a, OrderState::Returned, null);
            $i === 0 && $this->pay("$a,,0,65,0,-65");
            $order = app(MoveOrder::class)($order->id, OrderState::Sent, $order->refresh()->version, true);
            $this->actingAs($this->owner)->post('/s/rongdhonu/parcels/'.Parcel::query()->where('code', $a)->value('id').'/cancel')->assertSessionHasNoErrors();
            $this->enter();
            app(StartParcel::class)->byHand($order->id, $order->refresh()->version, 'Pathao', $b);
            $order = app(MoveOrder::class)($order->id, OrderState::Delivered, $order->refresh()->version, true);
            $this->assertSame([], $this->pay(($i === 0 ? '' : "$a,,0,65,0,-65\n")."$b,,1920,130,0,1790"), $way);
            $this->assertSame([19500, 0], [$this->charge($order), $this->owed()], $way);
        }
        // Only the payment with both of them does not count any more. The first order keeps what was taken for it.
        $this->turn();
        $this->assertSame(192000, $this->owed());
        $this->assertSame([19500, null], [$this->charge(Order::query()->orderBy('id')->firstOrFail()), $this->charge($order)]);
    }

    public function test_a_parcel_in_a_counted_payment_is_not_taken_off(): void
    {
        $order = $this->parcel('A1');
        $parcel = Parcel::query()->where('order_id', $order->id)->value('id');
        $this->pay('A1,,1000,130,0,870');
        $this->actingAs($this->owner)->post("/s/rongdhonu/parcels/$parcel/cancel")->assertSessionHasErrors('parcel');
        $this->enter();
        $this->assertSame(92000, $this->owed());
        $this->turn();
        $this->actingAs($this->owner)->post("/s/rongdhonu/parcels/$parcel/cancel")->assertSessionHasNoErrors();
    }

    public function test_a_parcel_taken_off_while_its_payment_is_counted_stops_the_payment(): void
    {
        $order = $this->parcel('A1');
        $this->send(self::HEAD."\nA1,,1920,130,0,1790");
        $seen = $this->seen();
        $done = false;
        DB::listen(function ($query) use ($order, &$done): void {
            if (! $done && str_starts_with($query->sql, 'insert into "payout_lines"')) {
                $done = true;
                DB::table('parcels')->where('order_id', $order->id)->update(['state' => 'cancelled']);
            }
        });
        $this->actingAs($this->owner)->post("/s/rongdhonu/payouts/{$seen['id']}/close", ['seen' => $seen['seen']])->assertSessionHasErrors('payout');
        $this->enter();
        $this->assertTrue($done);
        $this->assertSame(['open', 0], [Payout::query()->sole()->state, PayoutLine::query()->count()]);
    }

    public function test_a_payment_closed_while_the_courier_answers_keeps_the_parcel_too(): void
    {
        $order = $this->parcel('A1');
        $parcel = Parcel::query()->where('order_id', $order->id)->firstOrFail();
        $this->pay('A1,,1000,130,0,870');
        try {
            // The first look was before the payment, so only the one under the lock is left.
            app(KeepAnswer::class)->letGo($parcel->id);
            $this->fail('The parcel was taken off.');
        } catch (ParcelRefused $e) {
            $this->assertSame('counted', $e->reason);
        }
        $this->assertSame('booked', $parcel->refresh()->state);
        $this->assertSame(0, DB::table('order_events')->where('order_id', $order->id)->where('kind', 'parcel_off')->count());
    }

    public function test_the_charge_follows_an_order_that_was_put_right(): void
    {
        $order = $this->parcel('A1');
        $this->letGo($order, 179000);
        $this->assertSame(192000, $this->charge($order));
        // It was no delivery after all: the money that did not come is no cost then.
        $order = app(MoveOrder::class)($order->id, OrderState::Sent, $order->refresh()->version, true);
        $order = app(MoveOrder::class)($order->id, OrderState::Returned, $order->version, true);
        $this->assertSame([13000, -13000], [$this->charge($order), $this->owed()]);
        $this->pay('A1,,0,130,0,-130');
        $this->assertSame([13000, 0], [$this->charge($order), $this->owed()]);

        // A charge typed later counts in what the courier may take.
        $other = $this->parcel('A2', charge: 13000);
        $this->pay('A2,,1920,150,0,1770');
        $this->assertSame([15000, 2000], [$this->charge($other), $this->owed()]);
        app(TypeCharge::class)([$other->id], 15000);
        $this->assertSame([15000, 0], [$this->charge($other), $this->owed()]);
    }

    public function test_a_name_that_fits_two_parcels_is_asked_about(): void
    {
        $one = $this->parcel('X9');
        $this->parcel((string) $one->number);
        $this->send("Order No,Collected,Delivery Charge,Payout\n$one->number,1920,130,1790");
        $this->assertSame([['many']], array_column($this->seen()['wrong'], 'faults'));
    }

    public function test_a_buyer_called_total_is_no_sum(): void
    {
        $this->parcel('T1');
        $this->parcel('T2');
        $this->send("Customer,Tracking ID,Collected,Delivery Charge,Payout\nRahim,T1,1920,130,1790\nTotal Care,T2,1920,130,1790\nTotal,2,3840,260,3580");
        $seen = $this->seen();
        $this->assertSame([2, [], 358000], [$seen['right_count'], $seen['missing'], $seen['said']]);
    }

    public function test_a_sum_is_a_sum_whatever_word_stands_beside_it(): void
    {
        $this->parcel('A1');
        foreach (['Total Amount,,', 'Total (1),,', 'Total 1 parcels,,', 'মোট টাকা,,', ',Total Amount,', 'Grand Total:,,'] as $at => $sum) {
            $this->send(self::HEAD."\nA1,,1920,130,0,1790\n{$sum}1920,130,0,1790", "P-$at")->assertSessionHasNoErrors();
            $seen = $this->seen();
            $this->assertSame([1, [], 179000], [$seen['right_count'], $seen['wrong'], $seen['said']], $sum);
            $this->actingAs($this->owner)->delete("/s/rongdhonu/payouts/{$seen['id']}")->assertRedirect();
            $this->enter();
        }
    }

    public function test_a_sheet_with_formulas_is_read_by_what_stood_on_the_screen(): void
    {
        $this->parcel('A1');
        $path = (string) tempnam(sys_get_temp_dir(), 'pay');
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRow(SheetRow::fromValues(explode(',', self::HEAD)));
        $writer->addRow(new SheetRow([new StringCell('A1'), new StringCell(''), new NumericCell(1920), new NumericCell(130), new NumericCell(0), new FormulaCell('=C2-D2-E2', 1790)]));
        $writer->close();
        $this->send((string) file_get_contents($path), name: 'pay.xlsx')->assertSessionHasNoErrors();
        unlink($path);
        $this->assertSame([1, []], [$this->seen()['right_count'], $this->seen()['wrong']]);
    }

    public function test_the_rest_of_a_short_payment_is_not_paid_twice(): void
    {
        $this->parcel('A1');
        $this->assertSame([['less']], $this->pay('A1,,1900,130,0,1770'));
        $this->assertSame([], $this->pay('A1,,20,0,0,20'));
        $this->assertSame(0, $this->owed());
        $this->assertSame([['twice']], $this->pay('A1,,20.00,0,0,20'));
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
