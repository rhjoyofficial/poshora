<?php

namespace Tests\Feature;

use App\Modules\Buying\Actions\Buy;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Actions\TakePayment;
use App\Modules\Orders\Actions\WriteOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\StaffOrder;
use App\Modules\Profit\ByProduct;
use App\Modules\Profit\Facts;
use App\Modules\Profit\Http\Earned;
use App\Modules\Profit\Khata;
use App\Modules\Profit\Models\CostEntry;
use App\Modules\Profit\Models\OrderCost;
use App\Modules\Profit\Period;
use App\Modules\Shops\Models\Member;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Runs as the owner of the tables, because only that role can put things on another day. */
final class ProfitTest extends TestCase
{
    /** @var list<string> */
    protected array $connectionsToTransact = ['owner'];

    /** @var array<string, int> name => variant */
    private array $sizes = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'owner']);
        $user = $this->person();
        $shop = $this->shop($user);
        app(Tenant::class)->actAs($user->id);
        app(Tenant::class)->enter($shop);
    }

    private function thing(string $name, int $price): int
    {
        $product = Product::query()->create(['name' => $name, 'status' => 'live']);

        return $this->sizes[$name] = Variant::query()->create(['product_id' => $product->id, 'price' => $price])->id;
    }

    /** @param array<string, int> $goods */
    private function order(array $goods, int $lowered = 0, int $delivery = 7000): Order
    {
        $lines = [];
        $total = $delivery - $lowered;
        foreach ($goods as $name => $pieces) {
            $lines[$this->sizes[$name]] = $pieces;
            $total += Variant::query()->findOrFail($this->sizes[$name])->price * $pieces;
        }

        return app(WriteOrder::class)->take(
            new StaffOrder(new Buyer('Labonee', '+8801819336200', 'House 14', 'dhaka'), Basket::of($lines), $delivery, $lowered, $total),
            'hand', (string) Str::uuid(),
        );
    }

    private function move(Order $order, OrderState ...$steps): Order
    {
        foreach ($steps as $to) {
            $order = app(MoveOrder::class)($order->id, $to, $order->version, true);
        }

        return $order;
    }

    private function sent(Order $order): Order
    {
        return $this->move($order, OrderState::Confirmed, OrderState::Packed, OrderState::Sent);
    }

    /** @param array<string, string> $moments */
    private function onDay(string $table, int $id, array $moments): void
    {
        DB::statement('set constraints all immediate');
        DB::statement("alter table $table disable trigger user");
        DB::table($table)->where('id', $id)->update($moments);
        DB::statement("alter table $table enable trigger user");
        DB::statement('set constraints all deferred');
    }

    private function charge(Order $order, ?int $charge, bool $byCourier = false): void
    {
        if ($charge === null) {
            return;
        }
        if (! $byCourier) {
            OrderCost::query()->create(['order_id' => $order->id, 'source' => 'person', 'amount' => $charge]);

            return;
        }
        DB::statement('set constraints all immediate');
        DB::statement('alter table parcels disable trigger user');
        DB::table('parcels')->insert(['shop_id' => $order->shop_id, 'order_id' => $order->id, 'courier' => 'steadfast', 'ref' => "T$order->id", 'state' => 'booked', 'charge' => $charge]);
        DB::statement('alter table parcels enable trigger user');
        DB::statement('set constraints all deferred');
    }

    private function bought(string $name, int $pieces, int $each, int $transport = 0, string $day = '2026-12-01'): void
    {
        app(Buy::class)(
            ['day' => $day, 'supplier_id' => null, 'transport' => $transport, 'paid' => $pieces * $each + $transport, 'how' => 'cash', 'bill' => null, 'note' => null],
            [$this->sizes[$name] => ['quantity' => $pieces, 'amount' => $pieces * $each]], (string) Str::uuid(),
        );
    }

    public function test_the_program_finds_what_was_worked_out_by_hand(): void
    {
        $hand = require base_path('tests/examples/december.php');
        foreach ($hand['price'] as $name => $price) {
            $this->thing($name, $price);
        }
        app(StockBook::class)->move($this->sizes['earring'], Kind::Opening, 20);

        // What happened, in the order of the days: goods come in before parcels leave.
        $story = [];
        foreach ($hand['bought'] as $buy) {
            $story[] = [$buy[0], 0, 0, fn () => $this->bought($buy[1], $buy[2], $buy[3], $buy[4], sprintf('2026-12-%02d', $buy[0]))];
        }
        $orders = [];
        foreach ($hand['orders'] as $number => $o) {
            $story[] = [$o[0], 1, $number, function () use ($o, $number, &$orders): void {
                $orders[$number] = $this->sent($this->order($o[3], $o[4], $o[5]));
            }];
        }
        $broken = null;
        $story[] = [21, 2, 0, function () use (&$broken): void {
            $broken = app(StockBook::class)->move($this->sizes['saree'], Kind::Damaged, -1);
        }];
        usort($story, fn (array $a, array $b) => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);
        foreach ($story as $step) {
            $step[3]();
        }
        $this->assertNotNull($broken);
        $this->onDay('stock_moves', $broken->id, ['created_at' => '2026-12-21 12:00+06']);

        foreach ($hand['orders'] as $number => $o) {
            // Half of the charges come from the courier, half were typed.
            $this->charge($orders[$number], $o[6], $number % 2 === 0);
            if ($o[1] !== null) {
                $this->move($orders[$number], OrderState::from($o[2]));
                $this->onDay('orders', $orders[$number]->id, [$o[2] === 'delivered' ? 'delivered_at' : 'ended_at' => sprintf('2026-12-%02d 15:30+06', $o[1])]);
            }
        }
        foreach ($hand['costs'] as [$day, $kind, $about, $amount]) {
            CostEntry::query()->create([
                'once_key' => (string) Str::uuid(), 'day' => sprintf('2026-12-%02d', $day), 'kind' => $kind, 'amount' => $amount,
                'product_id' => $about === null ? null : Variant::query()->findOrFail($this->sizes[$about])->product_id,
            ]);
        }

        // Each order for itself.
        $facts = app(Facts::class);
        foreach ($hand['orders'] as $number => $o) {
            $one = $facts->order($orders[$number]->id);
            $left = $one !== null && $one->counts && ($one->sold || $one->refused) ? ($one->sold ? $one->total - $one->cost : 0) - $one->charge : null;
            $this->assertSame($o[7], $left === null ? null : (int) $left, "Order $number");
        }

        // The month.
        $december = Period::month('2026-12');
        $this->assertNotNull($december);
        $khata = app(Khata::class)->of($december);
        $month = $hand['month'];
        $this->assertSame(
            [$month['sales'], $month['goods'], $month['courier'], $month['return_courier'], $month['damaged'], $month['ads'], $month['packing'], $month['staff'], 0, $month['other'], $month['profit'], $month['on_the_way']],
            [$khata['sales'], $khata['goods'], $khata['courier'], $khata['refused'], $khata['damaged'], ...array_values($khata['costs']), $khata['left'], $khata['on_the_way']['total']],
        );
        $this->assertSame(['cost' => 2, 'charge' => 1, 'damaged' => 0], $khata['missing']);

        // Each product.
        $found = app(ByProduct::class)->of($december);
        $names = [];
        foreach ($this->sizes as $name => $variant) {
            $names[Variant::query()->findOrFail($variant)->product_id] = $name;
        }
        $products = [];
        foreach ($found['products'] as $id => $row) {
            $products[$names[$id]] = $row;
        }
        ksort($products);
        ksort($hand['products']);
        $this->assertSame($hand['products'], $products);
        $this->assertSame($hand['ads_left'], $found['ads_left']);
    }

    private function month(string $month): Period
    {
        return Period::month($month) ?? $this->fail('No such month.');
    }

    /** @phpstan-impure */
    private function left(string $month): int
    {
        return app(Khata::class)->of($this->month($month))['left'];
    }

    public function test_a_day_ends_at_midnight_in_dhaka(): void
    {
        $this->thing('saree', 185000);
        $this->bought('saree', 5, 100000);
        foreach (['2026-12-31 23:59:59+06' => 1000, '2027-01-01 00:00:00+06' => 2000] as $moment => $charge) {
            $order = $this->move($this->sent($this->order(['saree' => 1])), OrderState::Delivered);
            $this->charge($order, $charge);
            $this->onDay('orders', $order->id, ['delivered_at' => $moment]);
        }

        $this->assertSame(92000 - 1000, $this->left('2026-12'));
        $this->assertSame(92000 - 2000, $this->left('2027-01'));
        $this->assertSame(0, $this->left('2026-11'));
    }

    public function test_a_sale_that_comes_back_later_leaves_the_old_month_alone(): void
    {
        $this->thing('saree', 185000);
        $this->bought('saree', 5, 100000);
        $order = $this->move($this->sent($this->order(['saree' => 1])), OrderState::Delivered, OrderState::Returned);
        $this->charge($order, 6000);
        $this->onDay('orders', $order->id, ['delivered_at' => '2026-12-20 12:00+06', 'ended_at' => '2027-01-03 12:00+06']);

        $this->assertSame(86000, $this->left('2026-12'));
        $this->assertSame(-92000, $this->left('2027-01'));
        $january = app(ByProduct::class)->of($this->month('2027-01'));
        $this->assertSame([-92000], array_column($january['products'], 'left'));

        // Both in one month: only the courier is left to pay.
        $this->onDay('orders', $order->id, ['ended_at' => '2026-12-29 12:00+06']);
        $this->assertSame(-6000, $this->left('2026-12'));
        $this->assertSame([-6000], array_column(app(ByProduct::class)->of($this->month('2026-12'))['products'], 'left'));
        $this->assertSame(0, $this->left('2027-01'));
    }

    public function test_what_is_not_known_is_listed_and_comes_in_when_it_is_known(): void
    {
        $this->thing('saree', 185000);
        app(StockBook::class)->move($this->sizes['saree'], Kind::Opening, 5);
        $order = $this->move($this->sent($this->order(['saree' => 2])), OrderState::Delivered);
        $this->onDay('orders', $order->id, ['delivered_at' => '2026-12-20 12:00+06']);
        $khata = fn (): array => app(Khata::class)->of($this->month('2026-12'));

        $this->assertSame([0, 0, ['cost' => 1, 'charge' => 0, 'damaged' => 0]], [$khata()['sales'], $khata()['left'], $khata()['missing']]);
        $this->assertSame([], app(ByProduct::class)->of($this->month('2026-12'))['products']);

        app(StockBook::class)->move($this->sizes['saree'], Kind::Cost, 0, 100000);
        $this->assertSame(['cost' => 0, 'charge' => 1, 'damaged' => 0], $khata()['missing']);

        // The courier's word, then a person's, then the payout: the stronger one counts.
        $this->charge($order, 9000, byCourier: true);
        $this->assertSame(377000 - 200000 - 9000, $khata()['left']);
        $this->charge($order, 0);
        $this->assertSame(177000, $khata()['left']);
        OrderCost::query()->create(['order_id' => $order->id, 'source' => 'payout', 'amount' => 6500]);
        $this->assertSame(170500, $khata()['left']);
        $this->assertSame(['cost' => 0, 'charge' => 0, 'damaged' => 0], $khata()['missing']);
    }

    public function test_money_that_was_paid_ahead_for_a_refused_parcel_stays_with_the_shop(): void
    {
        $this->thing('saree', 185000);
        $this->bought('saree', 5, 100000);
        $order = $this->order(['saree' => 1]);
        $order = app(TakePayment::class)($order->id, 13000, 'bkash', null, (string) Str::uuid());
        $order = $this->move($this->sent($order), OrderState::Returned);
        $this->charge($order, 13000);
        $khata = app(Khata::class)->of(Period::thisMonth());
        $this->assertSame([13000, 13000, 0], [$khata['kept'], $khata['refused'], $khata['left']]);
        $this->assertSame([0], array_column(app(ByProduct::class)->of(Period::thisMonth())['products'], 'left'));

        app(TakePayment::class)($order->id, -13000, 'bkash', null, (string) Str::uuid());
        $khata = app(Khata::class)->of(Period::thisMonth());
        $this->assertSame([0, -13000], [$khata['kept'], $khata['left']]);
        $this->assertSame([-13000], array_column(app(ByProduct::class)->of(Period::thisMonth())['products'], 'left'));
    }

    public function test_the_order_and_the_month_say_the_same_about_an_unknown_price(): void
    {
        $this->thing('saree', 185000);
        app(StockBook::class)->move($this->sizes['saree'], Kind::Opening, 5);
        $order = $this->move($this->sent($this->order(['saree' => 1])), OrderState::Delivered, OrderState::Returned);
        $this->charge($order, 6000);
        $owner = Member::query()->firstOrFail();
        $this->assertSame([null, 0], [Earned::of($order, $owner)['left'] ?? null, $this->left(now('Asia/Dhaka')->format('Y-m'))]);
        app(StockBook::class)->move($this->sizes['saree'], Kind::Cost, 0, 100000);
        $this->assertSame([-6000, -6000], [Earned::of($order, $owner)['left'] ?? null, $this->left(now('Asia/Dhaka')->format('Y-m'))]);
    }

    public function test_the_parts_always_make_the_whole(): void
    {
        foreach (['a' => 100, 'b' => 33333, 'c' => 70001, 'free' => 0] as $name => $price) {
            $this->thing($name, $price);
            $this->bought($name, 60, random_int(1, 90000), random_int(0, 999));
        }
        $names = array_keys($this->sizes);
        foreach (range(1, 14) as $i) {
            shuffle($names);
            $goods = [];
            foreach (array_slice($names, 0, random_int(1, 4)) as $name) {
                $goods[$name] = random_int(1, 3);
            }
            $order = $this->move($this->sent($this->order($goods, 0, random_int(0, 13000))), ...[
                [OrderState::Delivered], [OrderState::Returned], [OrderState::Delivered, OrderState::Returned],
            ][$i % 3]);
            $this->charge($order, random_int(0, 15000));
        }
        $today = now('Asia/Dhaka')->format('Y-m-d');
        CostEntry::query()->create(['once_key' => (string) Str::uuid(), 'day' => $today, 'kind' => 'ads', 'amount' => 99991]);

        $khata = app(Khata::class)->of(Period::thisMonth());
        $all = app(ByProduct::class)->of(Period::thisMonth());
        $this->assertSame($khata['left'], array_sum(array_column($all['products'], 'left')) - $all['ads_left']);
        $this->assertSame([0, 0, 0], array_values($khata['missing']));
        $this->assertSame(99991, array_sum(array_column($all['products'], 'ads')) + $all['ads_left']);
    }

    public function test_another_shop_is_not_in_the_books(): void
    {
        $this->thing('saree', 185000);
        $this->bought('saree', 5, 100000);
        $order = $this->move($this->sent($this->order(['saree' => 1])), OrderState::Delivered);
        $this->charge($order, 6000);
        $this->assertSame(86000, app(Khata::class)->of(Period::thisMonth())['left']);

        $other = $this->person('+8801712000009', 'Rina');
        app(Tenant::class)->enter($this->shop($other, 'other'));
        $this->assertSame([0, 0, 0], [($khata = app(Khata::class)->of(Period::thisMonth()))['left'], $khata['delivered'], $khata['on_the_way']['orders']]);
        $this->assertNull(app(Facts::class)->order($order->id));
        $this->assertSame([], app(ByProduct::class)->of(Period::thisMonth())['products']);
    }
}
