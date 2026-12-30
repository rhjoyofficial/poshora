<?php

namespace Tests\Feature;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Actions\PlaceOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Models\Coupon;
use App\Modules\Orders\Models\Customer;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderLine;
use App\Modules\Orders\OrderRefused;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Tenancy\Tenant;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class PlaceOrderTest extends TestCase
{
    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->shop = $this->shop($this->person());
        app(Tenant::class)->enter($this->shop);
        $this->shop->update(['status' => 'live']);
        ShopFront::mine()->update(['delivery_dhaka' => 7000, 'delivery_outside' => 13000]);
    }

    private function thing(int $price = 185000, ?int $pieces = 5, string $status = 'live'): Variant
    {
        $product = Product::query()->create(['name' => 'Sari', 'status' => $status, 'option1_name' => 'Colour']);
        $variant = Variant::query()->create(['product_id' => $product->id, 'price' => $price, 'option1' => 'Blue']);
        if ($pieces !== null) {
            app(StockBook::class)->move($variant->id, Kind::Opening, $pieces);
        }

        return $variant;
    }

    /**
     * @param  array<int, int>  $lines
     * @param  'dhaka'|'outside'  $area
     */
    private function order(array $lines, int $seen, string $area = 'outside', ?string $code = null, ?string $key = null, string $phone = '+8801819336200'): Order
    {
        return app(PlaceOrder::class)(Basket::of($lines), new Buyer('Labonee', $phone, 'House 14, Road 3', $area), $key ?? (string) Str::uuid(), $seen, $code);
    }

    private function refused(Closure $work): string
    {
        $before = Order::query()->count();
        try {
            $work();
        } catch (OrderRefused $e) {
            $this->assertSame($before, Order::query()->count());

            return $e->reason;
        }
        $this->fail('The order was taken.');
    }

    public function test_an_order_copies_names_and_prices_and_adds_up(): void
    {
        $sari = $this->thing();
        $order = $this->order([$sari->id => 2], 383000);

        $this->assertSame([1001, 370000, 0, 13000, 383000, 'new', 'cod'],
            [$order->number, $order->subtotal, $order->discount, $order->delivery, $order->total, $order->state->value, $order->pay_by]);
        $this->assertSame(1, preg_match('/^[0-9a-f]{32}$/', $order->token));

        $sari->update(['price' => 1]);
        $sari->product->update(['name' => 'Other']);
        $line = OrderLine::query()->firstOrFail();
        $this->assertSame(['Sari', 'Blue', 185000, 2], [$line->name, $line->label, $line->price, $line->quantity]);
        $this->assertSame(['placed'], $order->events()->pluck('kind')->all());
    }

    public function test_the_offer_price_and_the_area_count(): void
    {
        $sari = $this->thing();
        $sari->update(['offer_price' => 150000]);

        $this->assertSame(157000, $this->order([$sari->id => 1], 157000, 'dhaka')->total);
    }

    public function test_free_delivery_looks_at_what_is_paid_for_the_goods(): void
    {
        $sari = $this->thing(100000);
        ShopFront::mine()->update(['free_from' => 200000]);
        Coupon::query()->create(['code' => 'LESS100', 'kind' => 'taka', 'value' => 10000]);

        $this->assertSame(0, $this->order([$sari->id => 2], 200000)->delivery);
        $this->assertSame(13000, $this->order([$sari->id => 2], 203000, code: 'LESS100')->delivery);
    }

    public function test_a_changed_price_must_be_seen_first(): void
    {
        $sari = $this->thing();
        $sari->update(['price' => 200000]);

        $this->assertSame('changed', $this->refused(fn () => $this->order([$sari->id => 1], 198000)));
        $this->assertSame('changed', $this->refused(fn () => $this->order([$sari->id => 1], 1)));
    }

    public function test_what_cannot_be_ordered(): void
    {
        $few = $this->thing(pieces: 1);
        $uncounted = $this->thing(pieces: null);
        $draft = $this->thing(status: 'draft');
        $retired = $this->thing(pieces: 0);
        $retired->update(['active' => false]);

        $other = $this->shop($this->person('+8801712000002', 'Karim'), 'karim-store');
        $theirs = app(Tenant::class)->run($other, fn () => $this->thing());

        foreach ([[$few->id => 2], [$uncounted->id => 1], [$draft->id => 1], [$retired->id => 1], [$theirs->id => 1], [$few->id => 1, $theirs->id => 1], []] as $lines) {
            $this->assertSame('basket', $this->refused(fn () => $this->order($lines, 198000)));
        }
    }

    public function test_held_pieces_are_not_for_sale_and_an_order_holds_nothing(): void
    {
        $sari = $this->thing(pieces: 2);
        app(StockBook::class)->hold(['order', 5], [$sari->id => 1]);

        $this->order([$sari->id => 1], 198000);
        $this->assertSame(1, $sari->level()->firstOrFail()->held);
        $this->assertSame('basket', $this->refused(fn () => $this->order([$sari->id => 2], 383000)));
    }

    public function test_selling_without_stock_is_the_owners_choice(): void
    {
        $sari = $this->thing(pieces: null);
        $sari->update(['sell_without_stock' => true]);

        $this->assertSame(1001, $this->order([$sari->id => 3], 568000)->number);
    }

    #[DataProvider('closedShops')]
    public function test_a_shop_that_is_not_open_takes_no_order(string $status): void
    {
        $sari = $this->thing();
        $this->shop->update(['status' => $status]);

        $this->assertSame('closed', $this->refused(fn () => $this->order([$sari->id => 1], 198000)));
    }

    /** @return list<array{string}> */
    public static function closedShops(): array
    {
        return [['draft'], ['paused'], ['closed']];
    }

    public function test_no_delivery_charge_means_not_open(): void
    {
        $sari = $this->thing();
        ShopFront::mine()->update(['delivery_outside' => null]);

        $this->assertSame('closed', $this->refused(fn () => $this->order([$sari->id => 1], 192000, 'dhaka')));
    }

    public function test_one_page_makes_one_order(): void
    {
        $sari = $this->thing();
        $key = (string) Str::uuid();

        $first = $this->order([$sari->id => 1], 198000, key: $key);
        // Sent again after the price changed: the buyer still gets the order that was made.
        $sari->update(['price' => 1]);
        $again = $this->order([$sari->id => 1], 198000, key: $key);

        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, Order::query()->count());
    }

    public function test_numbers_follow_each_other_without_gaps(): void
    {
        $sari = $this->thing();
        $this->order([$sari->id => 1], 198000);
        $this->refused(fn () => $this->order([$sari->id => 9], 198000));

        $this->assertSame(1002, $this->order([$sari->id => 1], 198000)->number);
    }

    public function test_the_same_phone_is_one_customer(): void
    {
        $sari = $this->thing();
        $this->order([$sari->id => 1], 198000);
        $this->order([$sari->id => 1], 198000);
        $this->order([$sari->id => 1], 198000, phone: '+8801819336201');

        $this->assertSame(2, Customer::query()->count());
    }

    public function test_one_phone_cannot_flood_a_shop(): void
    {
        $sari = $this->thing(pieces: 50);
        foreach (range(1, 6) as $_) {
            $this->order([$sari->id => 1], 198000);
        }

        $this->assertSame('busy', $this->refused(fn () => $this->order([$sari->id => 1], 198000)));
        $this->assertSame(1007, $this->order([$sari->id => 1], 198000, phone: '+8801819336201')->number);
    }

    public function test_corrections_do_not_use_up_the_limit(): void
    {
        $sari = $this->thing();
        foreach (range(1, 12) as $_) {
            $this->refused(fn () => $this->order([$sari->id => 1], 1));
        }

        $this->assertSame(1001, $this->order([$sari->id => 1], 198000)->number);
    }

    public function test_coupons(): void
    {
        $sari = $this->thing(185050);
        Coupon::query()->create(['code' => 'TEN', 'kind' => 'percent', 'value' => 10, 'least_total' => 200000]);
        Coupon::query()->create(['code' => 'BIG', 'kind' => 'taka', 'value' => 99999999]);
        Coupon::query()->create(['code' => 'OFF', 'kind' => 'taka', 'value' => 100, 'active' => false]);
        Coupon::query()->create(['code' => 'OLD', 'kind' => 'taka', 'value' => 100, 'ends_at' => now()->subMinute()]);
        Coupon::query()->create(['code' => 'SOON', 'kind' => 'taka', 'value' => 100, 'starts_at' => now()->addMinute()]);

        // 10% of 3,701.00 is 370.10; whole taka only.
        $this->assertSame(37000, $this->order([$sari->id => 2], 370100 - 37000 + 13000, code: 'TEN')->discount);
        // Never more than the goods.
        $this->assertSame(13000, $this->order([$sari->id => 1], 13000, code: 'BIG')->total);

        foreach (['TEN', 'OFF', 'OLD', 'SOON', 'NOPE'] as $code) {
            $this->assertSame('coupon', $this->refused(fn () => $this->order([$sari->id => 1], 198050, code: $code)), $code);
        }
    }

    public function test_a_coupon_stops_at_its_limit_and_a_refused_order_does_not_use_it(): void
    {
        $sari = $this->thing();
        $coupon = Coupon::query()->create(['code' => 'ONCE', 'kind' => 'taka', 'value' => 5000, 'use_limit' => 1]);

        $this->refused(fn () => $this->order([$sari->id => 1], 1, code: 'ONCE'));
        $this->assertSame(0, $coupon->refresh()->used);
        $this->order([$sari->id => 1], 193000, code: 'ONCE');
        $this->assertSame(1, $coupon->refresh()->used);
        $this->assertSame('coupon', $this->refused(fn () => $this->order([$sari->id => 1], 193000, code: 'ONCE')));
    }

    /** The database is the last guard: wrong sums cannot be saved, whatever the code does. */
    public function test_the_database_refuses_an_order_that_does_not_add_up(): void
    {
        $sari = $this->thing();
        $order = $this->order([$sari->id => 1], 198000);
        $copy = (array) DB::table('orders')->where('id', $order->id)->first();
        unset($copy['id'], $copy['number'], $copy['address_key']);

        $try = fn (array $change, int $linePrice) => DB::transaction(function () use ($copy, $change, $linePrice, $sari): void {
            $id = DB::table('orders')->insertGetId(array_merge($copy, ['token' => bin2hex(random_bytes(16)), 'once_key' => Str::uuid()], $change));
            DB::table('order_lines')->insert(['shop_id' => $copy['shop_id'], 'order_id' => $id, 'variant_id' => $sari->id, 'name' => 'x', 'price' => $linePrice, 'quantity' => 1]);
            DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        });

        foreach ([[['total' => 1], 185000], [['delivery' => -13000, 'total' => 172000], 185000], [[], 1]] as [$change, $linePrice]) {
            try {
                $try($change, $linePrice);
                $this->fail('Saved a wrong sum.');
            } catch (QueryException $e) {
                $this->assertContains($e->getCode(), ['23514', 'PS005']);
            } finally {
                DB::statement('SET CONSTRAINTS ALL DEFERRED');
            }
        }
    }

    #[DataProvider('frozen')]
    public function test_what_was_ordered_cannot_be_rewritten(string $sql): void
    {
        $this->order([$this->thing()->id => 1], 198000);

        $this->expectExceptionMessage('permission denied');
        DB::statement($sql);
    }

    /** @return list<array{string}> */
    public static function frozen(): array
    {
        return [
            ['update orders set paid = 1'], ['update orders set number = 1'], ['update orders set token = \'x\''], ['delete from orders'],
            ['update order_lines set price = 1'], ['update order_payments set amount = 1'], ['delete from order_payments'],
            ['update customer_notes set text = \'x\''], ['delete from customer_notes'],
            ['update order_events set kind = \'x\''], ['delete from order_events'], ['update order_counters set last = 1'], ['delete from customers'],
        ];
    }
}
