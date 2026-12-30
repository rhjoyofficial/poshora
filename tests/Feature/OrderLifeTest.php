<?php

namespace Tests\Feature;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Actions\PlaceOrder;
use App\Modules\Orders\Actions\TakePayment;
use App\Modules\Orders\Actions\WriteOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\BuyerHistory;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Coupon;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderPayment;
use App\Modules\Orders\OrderRefused;
use App\Modules\Orders\StaffOrder;
use App\Modules\Orders\Twins;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\Models\Level;
use App\Modules\Stock\StockBook;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class OrderLifeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $user = $this->person();
        $shop = $this->shop($user);
        app(Tenant::class)->actAs($user->id);
        app(Tenant::class)->enter($shop);
        $shop->update(['status' => 'live']);
        ShopFront::mine()->update(['delivery_dhaka' => 7000, 'delivery_outside' => 13000]);
    }

    private function thing(int $price = 100000, int $pieces = 5): Variant
    {
        $product = Product::query()->create(['name' => 'Sari', 'status' => 'live']);
        $variant = Variant::query()->create(['product_id' => $product->id, 'price' => $price]);
        app(StockBook::class)->move($variant->id, Kind::Opening, $pieces);

        return $variant;
    }

    /** @param array<int, int> $lines */
    private function typed(array $lines, int $total, int $lowered = 0, ?int $delivery = null, string $phone = '+8801819336200'): StaffOrder
    {
        return new StaffOrder(new Buyer('Labonee', $phone, 'House 14', 'dhaka'), Basket::of($lines), $delivery, $lowered, $total);
    }

    /** @param array<int, int> $lines */
    private function order(array $lines, int $total, string $phone = '+8801819336200'): Order
    {
        return app(WriteOrder::class)->take($this->typed($lines, $total, phone: $phone), 'hand', (string) Str::uuid());
    }

    private function move(Order $order, OrderState $to, bool $without = false): Order
    {
        $order = app(MoveOrder::class)($order->id, $to, $order->version, $without);
        // What the database looks at when the work is finished.
        DB::statement('set constraints all immediate');
        DB::statement('set constraints all deferred');

        return $order;
    }

    private function refused(string $reason, callable $work): OrderRefused
    {
        try {
            DB::transaction(fn () => $work());
        } catch (OrderRefused $e) {
            $this->assertSame($reason, $e->reason);

            return $e;
        }
        $this->fail("It should have been refused: $reason.");
    }

    /** @return array{int, int} */
    private function shelf(Variant $variant): array
    {
        $level = Level::query()->findOrFail($variant->id);

        return [$level->on_hand, $level->held];
    }

    public function test_an_order_goes_from_new_to_the_buyer(): void
    {
        $sari = $this->thing();
        $order = $this->order([$sari->id => 2], 207000);
        $this->assertSame([5, 0], $this->shelf($sari));

        $order = $this->move($order, OrderState::Confirmed);
        $this->assertSame([5, 2], $this->shelf($sari));
        $order = $this->move($order, OrderState::Packed);
        $order = $this->move($order, OrderState::Sent);
        $this->assertSame([3, 0], $this->shelf($sari));
        $this->assertNull($order->delivered_at);
        $order = $this->move($order, OrderState::Delivered);

        $this->assertNotNull($order->delivered_at);
        $this->assertSame(['written', 'confirmed', 'packed', 'sent', 'delivered'], OrderEvent::query()->orderBy('id')->pluck('kind')->all());
    }

    public function test_goods_that_came_back_are_not_on_the_shelf_before_somebody_looked(): void
    {
        $sari = $this->thing();
        $order = $this->order([$sari->id => 2], 207000);
        foreach ([OrderState::Confirmed, OrderState::Packed, OrderState::Sent, OrderState::Returned] as $to) {
            $order = $this->move($order, $to);
        }
        $this->assertSame([3, 0], $this->shelf($sari));

        // A wrong tap put right.
        $order = $this->move($order, OrderState::Sent);
        $this->assertNull($order->ended_at);
        $this->assertSame([3, 0], $this->shelf($sari));
        $this->assertSame('corrected', OrderEvent::query()->orderByDesc('id')->value('kind'));
    }

    public function test_cancelling_frees_the_goods_and_the_coupon(): void
    {
        $sari = $this->thing();
        $coupon = Coupon::query()->create(['code' => 'EID10', 'kind' => 'percent', 'value' => 10, 'use_limit' => 1]);
        $place = fn (string $phone) => app(PlaceOrder::class)(Basket::of([$sari->id => 1]), new Buyer('Labonee', $phone, 'House 14', 'dhaka'), (string) Str::uuid(), 97000, 'EID10')->refresh();

        $order = $this->move($place('+8801819336200'), OrderState::Confirmed);
        $this->assertSame([[5, 1], 1], [$this->shelf($sari), $coupon->refresh()->used]);
        $order = $this->move($order, OrderState::Cancelled);
        $this->assertSame([[5, 0], 0], [$this->shelf($sari), $coupon->refresh()->used]);

        // Somebody else used it meanwhile, so the cancelled order cannot come back with it.
        $other = $place('+8801712000077');
        $this->refused('coupon', fn () => app(MoveOrder::class)($order->id, OrderState::New, $order->version));
        $this->assertSame(1, $coupon->refresh()->used);

        $this->move($other, OrderState::Cancelled);
        $order = $this->move($order, OrderState::New);
        $this->assertNull($order->confirmed_at);
        $this->assertSame(1, $coupon->refresh()->used);
        $this->move($order, OrderState::Confirmed);
        $this->assertSame([5, 1], $this->shelf($sari));
    }

    public function test_every_wrong_step_is_refused_by_the_code_and_by_the_database(): void
    {
        $paths = [
            'new' => [], 'confirmed' => [OrderState::Confirmed], 'packed' => [OrderState::Confirmed, OrderState::Packed],
            'sent' => [OrderState::Confirmed, OrderState::Packed, OrderState::Sent],
            'delivered' => [OrderState::Confirmed, OrderState::Packed, OrderState::Sent, OrderState::Delivered],
            'returned' => [OrderState::Confirmed, OrderState::Packed, OrderState::Sent, OrderState::Returned],
            'cancelled' => [OrderState::Cancelled],
        ];
        $sari = $this->thing(pieces: 50);

        foreach ($paths as $from => $path) {
            $order = $this->order([$sari->id => 1], 107000);
            foreach ($path as $to) {
                $order = $this->move($order, $to);
            }
            foreach (OrderState::cases() as $to) {
                if (in_array($to, $order->state->next(), true)) {
                    continue;
                }
                $this->refused('step', fn () => app(MoveOrder::class)($order->id, $to, $order->version));
                if ($to !== $order->state) {
                    $this->breaks('PS006', fn () => DB::table('orders')->where('id', $order->id)->update(['state' => $to->value]));
                }
            }
            $this->assertSame($from, $order->refresh()->state->value);
        }
    }

    public function test_the_database_wants_the_shelf_to_fit_the_orders(): void
    {
        $sari = $this->thing();
        $order = $this->order([$sari->id => 2], 207000);
        // Confirmed without keeping anything.
        $this->breaks('PS007', fn () => DB::table('orders')->where('id', $order->id)->update(['state' => 'confirmed']));

        $order = $this->move($order, OrderState::Confirmed);
        $this->breaks('PS007', fn () => app(StockBook::class)->release(['order', $order->id]));
        $this->breaks('PS007', fn () => app(StockBook::class)->sell(['order', $order->id]));
        $this->breaks('PS005', fn () => DB::table('order_lines')->where('order_id', $order->id)->update(['quantity' => 1]));
        $this->breaks('PS005', fn () => DB::table('order_lines')->where('order_id', $order->id)->delete());

        $order = $this->move($order, OrderState::Packed);
        $this->breaks('PS006', fn () => DB::table('order_lines')->where('order_id', $order->id)->update(['quantity' => 1]));
        $this->breaks('PS006', fn () => DB::table('orders')->where('id', $order->id)->update(['address' => 'Elsewhere']));
        $this->assertSame([5, 2], $this->shelf($sari));
    }

    public function test_the_database_closes_the_side_doors_too(): void
    {
        $sari = $this->thing();
        $order = $this->move($this->move($this->order([$sari->id => 2], 207000), OrderState::Confirmed), OrderState::Packed);
        // Sent without taking anything from the shelf, or while it is still kept.
        $this->breaks('PS007', fn () => DB::table('orders')->where('id', $order->id)->update(['state' => 'sent']));
        $this->breaks('PS404', fn () => app(StockBook::class)->hold(['order', 987654], [$sari->id => 1]));
        $this->breaks('23514', fn () => app(StockBook::class)->hold(['Order', 987654], [$sari->id => 1]));

        $other = ['token' => str_repeat('a', 32), 'once_key' => (string) Str::uuid(), 'source' => 'hand', ...$order->only(['shop_id', 'customer_id', 'name', 'phone', 'address', 'area', 'subtotal', 'delivery', 'total'])];
        foreach ([['paid' => 100], ['state' => 'sent'], ['version' => 5], ['sent_at' => now()], ['delivered_at' => now()]] as $wrong) {
            $this->breaks('PS006', fn () => DB::table('orders')->insert([...$other, ...$wrong]));
        }

        $pay = fn (Order $order, int $amount) => DB::table('order_payments')->insert(['shop_id' => $order->shop_id, 'order_id' => $order->id, 'once_key' => (string) Str::uuid(), 'amount' => $amount, 'how' => 'cash']);
        $pay($order, 5000);
        $cancelled = $this->move($order->refresh(), OrderState::Cancelled);
        $this->breaks('PS006', fn () => $pay($cancelled, 100));
        $pay($cancelled, -5000);
        $this->assertSame(0, $order->refresh()->paid);
    }

    public function test_the_last_pieces_go_to_whoever_is_confirmed_first(): void
    {
        $sari = $this->thing(pieces: 3);
        $first = $this->order([$sari->id => 2], 207000);
        $second = $this->order([$sari->id => 2], 207000, '+8801712000077');
        $this->move($first, OrderState::Confirmed);

        $e = $this->refused('short', fn () => app(MoveOrder::class)($second->id, OrderState::Confirmed, $second->version));
        $this->assertSame($sari->id, $e->variantId);
        $this->assertSame([3, 2], $this->shelf($sari));
        $this->assertSame(OrderState::New, $second->refresh()->state);
        $this->assertSame(1, OrderEvent::query()->where('order_id', $second->id)->count());
    }

    public function test_an_old_page_changes_nothing(): void
    {
        $sari = $this->thing();
        $order = $this->order([$sari->id => 1], 107000);
        $old = $order->version;
        $this->move($order, OrderState::Confirmed);

        $this->refused('old_page', fn () => app(MoveOrder::class)($order->id, OrderState::Cancelled, $old));
        $this->refused('old_page', fn () => app(WriteOrder::class)->change($order->id, $old, $this->typed([$sari->id => 2], 207000)));
        $this->assertSame([5, 1], $this->shelf($sari));
    }

    public function test_a_confirmed_order_can_change_and_the_shelf_follows(): void
    {
        [$sari, $shirt] = [$this->thing(), $this->thing(50000, 2)];
        $order = $this->move($this->order([$sari->id => 2], 207000), OrderState::Confirmed);
        // The product costs more now, but this buyer was told the old price.
        $sari->update(['price' => 900000]);

        $order = app(WriteOrder::class)->change($order->id, $order->version, $this->typed([$sari->id => 1, $shirt->id => 2], 195000, lowered: 10000, delivery: 5000));
        DB::statement('set constraints all immediate');
        DB::statement('set constraints all deferred');
        $this->assertSame([[5, 1], [2, 2]], [$this->shelf($sari), $this->shelf($shirt)]);
        $this->assertSame([200000, 10000, 5000, 195000], [$order->subtotal, $order->lowered, $order->delivery, $order->total]);

        // More than there is: everything stays as it was.
        $e = $this->refused('short', fn () => app(WriteOrder::class)->change($order->id, $order->version, $this->typed([$shirt->id => 3], 157000)));
        $this->assertSame($shirt->id, $e->variantId);
        $this->assertSame([[5, 1], [2, 2]], [$this->shelf($sari), $this->shelf($shirt)]);
        $this->assertSame(195000, $order->refresh()->total);
    }

    public function test_wrong_sums_typed_by_the_seller(): void
    {
        $sari = $this->thing();
        $take = fn (StaffOrder $typed) => fn () => app(WriteOrder::class)->take($typed, 'hand', (string) Str::uuid());

        $this->refused('changed', $take($this->typed([$sari->id => 1], 1)));
        $this->refused('lowered', $take($this->typed([$sari->id => 1], 6900, lowered: 100100)));
        $this->refused('basket', $take($this->typed([], 7000)));
        $this->refused('basket', $take($this->typed([$sari->id => 1, 999999 => 1], 107000)));
        $sari->product->update(['status' => 'draft']);
        $this->refused('basket', $take($this->typed([$sari->id => 1], 107000)));
        ShopFront::mine()->update(['delivery_dhaka' => null, 'delivery_outside' => null]);
        $sari->product->update(['status' => 'live']);
        $this->refused('delivery', $take($this->typed([$sari->id => 1], 107000)));
        $this->assertSame(0, Order::query()->count());
    }

    public function test_the_same_form_sent_twice_is_one_order(): void
    {
        $sari = $this->thing();
        $key = (string) Str::uuid();
        $first = app(WriteOrder::class)->take($this->typed([$sari->id => 1], 107000), 'message', $key);

        $this->assertSame($first->id, app(WriteOrder::class)->take($this->typed([$sari->id => 1], 107000), 'message', $key)->id);
        $this->assertSame(1, Order::query()->count());
    }

    public function test_payments_stay_between_nothing_and_the_total(): void
    {
        $order = $this->order([$this->thing()->id => 1], 107000);
        $pay = fn (int $amount, ?string $key = null) => app(TakePayment::class)($order->id, $amount, 'bkash', '9HX21', $key ?? (string) Str::uuid());

        $key = (string) Str::uuid();
        $pay(7000, $key);
        $this->assertSame(7000, $pay(7000, $key)->paid);
        foreach ([0, 100001, -7001] as $amount) {
            $this->refused('payment', fn () => $pay($amount));
        }
        $this->breaks('23514', fn () => OrderPayment::query()->create(['order_id' => $order->id, 'once_key' => Str::uuid(), 'amount' => 900000, 'how' => 'cash']));
        $this->assertSame(107000, $pay(100000)->paid);

        // The order can no longer be made cheaper than what was paid.
        $order->refresh();
        $this->refused('paid', fn () => app(WriteOrder::class)->change($order->id, $order->version, $this->typed([$order->lines[0]->variant_id => 1], 106000, lowered: 1000)));
        $order = $this->move($order, OrderState::Cancelled);
        $this->refused('payment', fn () => $pay(1));
        $this->assertSame(0, $pay(-107000)->paid);
        $this->assertSame(0, (int) OrderPayment::query()->sum('amount'));
    }

    public function test_the_advance_rule_waits_for_money_or_for_a_decision(): void
    {
        $sari = $this->thing(pieces: 30);
        foreach ([OrderState::Delivered, OrderState::Returned, OrderState::Returned] as $end) {
            $order = $this->order([$sari->id => 1], 107000);
            foreach ([OrderState::Confirmed, OrderState::Packed, OrderState::Sent, $end] as $to) {
                $order = $this->move($order, $to);
            }
        }
        $history = BuyerHistory::of(['+8801819336200', '+8801712000077']);
        $this->assertSame([1, 2, 3], [$history['+8801819336200']->took, $history['+8801819336200']->returned, $history['+8801819336200']->parcels()]);
        $this->assertSame(0, $history['+8801712000077']->parcels());

        // The rule is off, so it is only advice.
        $this->move($this->order([$sari->id => 1], 107000), OrderState::Confirmed);
        ShopFront::mine()->update(['advance_on' => true]);
        $this->move($this->order([$sari->id => 1], 107000, '+8801712000077'), OrderState::Confirmed);

        $asked = $this->order([$sari->id => 1], 107000);
        $this->refused('advance', fn () => app(MoveOrder::class)($asked->id, OrderState::Confirmed, $asked->version));
        $this->move(app(TakePayment::class)($asked->id, 7000, 'bkash', null, (string) Str::uuid()), OrderState::Confirmed);
        $this->move($this->order([$sari->id => 1], 107000), OrderState::Confirmed, true);
        $this->assertSame('no_advance', OrderEvent::query()->orderByDesc('id')->value('kind'));
    }

    public function test_the_same_order_twice_is_seen_from_both_sides(): void
    {
        [$sari, $shirt] = [$this->thing(), $this->thing()];
        $one = $this->order([$sari->id => 1], 107000);
        $two = $this->order([$sari->id => 2, $shirt->id => 1], 307000);
        $other = $this->order([$shirt->id => 1], 107000, '+8801712000077');
        $ids = [$one->id, $two->id, $other->id];

        $this->assertSame([$one->id => [['id' => $two->id, 'number' => $two->number]], $two->id => [['id' => $one->id, 'number' => $one->number]]], Twins::of($ids));
        $this->move($two, OrderState::Cancelled);
        $this->assertSame([], Twins::of($ids));
    }

    private function breaks(string $code, callable $work): void
    {
        try {
            DB::transaction(function () use ($work): void {
                $work();
                DB::statement('set constraints all immediate');
            });
            $this->fail("The database should have refused it with $code.");
        } catch (QueryException $e) {
            $this->assertSame($code, $e->getCode(), $e->getMessage());
        } finally {
            DB::statement('set constraints all deferred');
        }
    }
}
