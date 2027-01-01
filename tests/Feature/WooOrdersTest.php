<?php

namespace Tests\Feature;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Models\Order;
use App\Modules\Woo\Models\WooGood;
use App\Modules\Woo\Models\WooOrder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Tests\PlanCase;
use Tests\WooThere;

/** Orders of the WooCommerce shop become orders here, once each and with their prices. */
final class WooOrdersTest extends PlanCase
{
    use WooThere;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openWoo();
    }

    public function test_an_order_comes_once_with_the_prices_of_over_there(): void
    {
        $this->sells(101, ['customer_note' => 'Call &amp; come', 'billing' => $this->person1(['state' => 'BD-10', 'city' => 'Chattogram'])]);
        $this->read();
        $this->read();
        $order = Order::query()->sole();
        $this->assertSame(['woo', 'new', 'Rahima Begum', '+8801819336200', 'House 7, Road 2, Chattogram', 'outside', 'Call & come'], [$order->source, $order->state->value, $order->name, $order->phone, $order->address, $order->area, $order->note]);
        // Ours costs 500 taka. The buyer saw 450 there.
        $this->assertSame([90000, 0, 0, 12000, 102000, 0], [$order->subtotal, $order->discount, $order->lowered, $order->delivery, $order->total, $order->paid]);
        $this->assertSame([[$this->saree->id, 45000, 2]], $order->lines->map(fn ($line) => [$line->variant_id, $line->price, $line->quantity])->all());
        $row = WooOrder::query()->sole();
        $this->assertSame(['made', null, $order->id, 'processing', '#101'], [$row->state, $row->why, $row->order_id, $row->there, $row->shown]);

        // What happens there later is only written down.
        $this->there[101] = ['status' => 'cancelled', 'date_paid_gmt' => '2027-03-20T06:00:00', 'date_modified_gmt' => '2027-03-20T07:00:00', 'total' => '5.00'] + $this->there[101];
        $this->read();
        $this->assertSame(['cancelled', true, 102000], [$row->refresh()->there, $row->paid, $row->total]);
        $this->assertSame(['new', 102000, 0], [$order->refresh()->state->value, $order->total, $order->paid]);
    }

    public function test_nobody_opens_such_an_order_in_the_checkout(): void
    {
        $this->sells(101);
        $this->read();
        $order = Order::query()->sole();
        // Nothing that is known over there leads to the key.
        foreach (['https://old.example#101', 'https://old.example/101'] as $known) {
            $this->assertNotSame(Uuid::uuid5(Uuid::NAMESPACE_URL, $known)->toString(), $order->once_key);
        }
        // And even with the key the public page does not show it.
        $answer = $this->withUnencryptedCookies(['basket' => "{$this->saree->id}.2"])->post('http://rongdhonu.poshora.test/checkout', [
            'key' => $order->once_key, 'name' => 'Stranger', 'phone' => '01811-111111', 'address' => 'House 1, Dhaka', 'area' => 'dhaka', 'seen_dhaka' => 107000, 'seen_outside' => 113000,
        ]);
        $this->assertStringNotContainsString($order->token, (string) $answer->headers->get('Location').$answer->getContent());
        $this->enter();
        $this->assertSame(['Rahima Begum', 1], [$order->refresh()->name, Order::query()->count()]);
    }

    public function test_an_order_that_was_deleted_here_does_not_come_back(): void
    {
        $this->sells(101);
        $this->read();
        $order = Order::query()->sole();
        $this->actingAs($this->owner)->post("/s/rongdhonu/bin/orders/$order->id", ['seen' => $order->version])->assertRedirect()->assertSessionHasNoErrors();
        $this->delete("/s/rongdhonu/bin/orders/$order->id")->assertRedirect()->assertSessionHasNoErrors();
        $this->enter();
        $this->read();
        $this->assertSame([0, 'made', null], [Order::withBinned()->count(), WooOrder::query()->sole()->state, WooOrder::query()->sole()->order_id]);

        // Nor after leaving and joining again.
        WooOrder::query()->update(['tried_at' => now()]);
        $this->woo->update(['read_until' => null]);
        $this->read();
        $this->assertSame(0, Order::withBinned()->count());
    }

    /** @return array<string, array{array<string, mixed>, int, int, int, int}> */
    public static function sums(): array
    {
        return [
            'three for a hundred' => [['line_items' => [self::line(3, '100.00')], 'total' => '220.00'], 10002, 2, 12000, 22000],
            'a coupon' => [['line_items' => [self::line(2, '900.00', ['total' => '800.00'])], 'total' => '920.00'], 90000, 10000, 12000, 92000],
            'tax and a fee' => [['line_items' => [self::line(1, '100.00', ['subtotal_tax' => '5.00'])], 'fee_lines' => [['total' => '10.00', 'total_tax' => '0.50']], 'shipping_tax' => '1.00', 'total' => '236.50'], 10500, 0, 13150, 23650],
            'a fee that takes off' => [['line_items' => [self::line(1, '100.00')], 'fee_lines' => [['total' => '-20.00']], 'total' => '200.00'], 10000, 2000, 12000, 20000],
            'rounded there' => [['line_items' => [self::line(1, '100.00')], 'total' => '220.01'], 10000, 0, 12001, 22001],
            'the same goods in two lines' => [['line_items' => [self::line(1, '100.00'), self::line(2, '150.00')], 'total' => '370.00'], 25002, 2, 12000, 37000],
            'a gift' => [['line_items' => [self::line(1, '0.00')], 'shipping_total' => '0.00', 'total' => '0.00'], 0, 0, 0, 0],
        ];
    }

    /** @param array<string, mixed> $more */
    #[DataProvider('sums')]
    public function test_the_buyer_pays_what_stood_there(array $more, int $goods, int $lowered, int $delivery, int $total): void
    {
        $this->sells(101, $more);
        $this->read();
        $order = Order::query()->sole();
        $this->assertSame([$goods, $lowered, $delivery, $total], [$order->subtotal, $order->lowered, $order->delivery, $order->total]);
        DB::statement('set constraints all immediate');
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function doubts(): array
    {
        return [
            'no phone' => [['billing' => ['first_name' => 'Rahima', 'address_1' => 'House 7, Road 2', 'phone' => '12345']], 'buyer'],
            'no address' => [['billing' => ['first_name' => 'Rahima', 'phone' => '01819336200']], 'buyer'],
            'dollars' => [['currency' => 'USD'], 'money'],
            'sums that do not fit' => [['total' => '5000.00'], 'money'],
            'a sum that is no number' => [['total' => '1e9'], 'money'],
            'half a piece' => [['line_items' => [['quantity' => 0.5] + self::line(1, '10.00')]], 'big'],
            'too many pieces in two lines' => [['line_items' => [self::line(900, '900.00'), self::line(900, '900.00')], 'total' => '1920.00'], 'big'],
            'no goods' => [['line_items' => []], 'big'],
            'a code that we do not know' => [['line_items' => [self::line(1, '900.00', ['product_id' => 9, 'sku' => 'BLUE'])]], 'goods'],
            'goods deleted there' => [['line_items' => [self::line(1, '900.00', ['product_id' => 0])]], 'goods'],
            'a word of their own' => [['status' => 'sent-by-bike'], 'state'],
        ];
    }

    /** @param array<string, mixed> $more */
    #[DataProvider('doubts')]
    public function test_what_is_not_clear_waits_with_the_reason(array $more, string $why): void
    {
        $this->sells(101, $more);
        $this->sells(102);
        $this->read();
        $row = WooOrder::query()->where('number', 101)->sole();
        $this->assertSame(['waits', $why, null], [$row->state, $row->why, $row->order_id]);
        // The next one is not held up, and nothing about the buyer is in the list.
        $this->assertSame(1, Order::query()->count());
        $this->assertStringNotContainsString('1819336200', (string) json_encode(DB::table('woo_orders')->get()));
    }

    public function test_an_order_that_is_none_yet_is_not_shown(): void
    {
        foreach (['pending', 'failed', 'cancelled', 'refunded', 'trash', 'checkout-draft'] as $i => $status) {
            $this->sells(101 + $i, ['status' => $status]);
        }
        $this->sells(99);
        $this->read();
        $this->assertSame([0, 0], [WooOrder::query()->count(), Order::query()->count()]);
        // Paid a little later.
        $this->there[101] = ['status' => 'processing', 'date_modified_gmt' => '2027-03-20T08:00:00'] + $this->there[101];
        $this->read();
        $this->assertSame(1, Order::query()->count());
    }

    public function test_goods_are_known_by_their_code_or_by_hand(): void
    {
        $this->sells(101, ['line_items' => [self::line(1, '900.00', ['product_id' => 9, 'sku' => 'BLUE', 'name' => 'Blue &ndash; M'])]]);
        $this->read();
        $good = WooGood::query()->sole();
        $this->assertSame([[$good->id], 'Blue - M'], [WooOrder::query()->sole()->missing, str_replace("\u{2013}", '-', $good->name)]);

        // Long after, so their list of changes does not hold it any more.
        $this->woo->update(['read_until' => '2027-03-20 09:00:00+00']);
        $this->read();
        $this->assertSame(0, Order::query()->count());
        $good->update(['variant_id' => $this->saree->id, 'by_hand' => true]);
        $this->read();
        $this->assertSame([1, 'made', []], [Order::query()->count(), WooOrder::query()->sole()->state, WooOrder::query()->sole()->missing]);

        // Or the code is given to one of ours afterwards, in other letters.
        $this->sells(102, ['date_modified_gmt' => '2027-03-20T10:00:00', 'line_items' => [self::line(1, '900.00', ['product_id' => 10, 'sku' => 'Green-5'])]]);
        $this->read();
        $this->assertSame(1, Order::query()->count());
        Variant::query()->create(['product_id' => Product::query()->create(['name' => 'Green', 'status' => 'draft'])->id, 'price' => 100, 'sku' => 'GREEN-5']);
        $this->read();
        $this->assertSame(2, Order::query()->count());
    }

    public function test_a_size_that_only_shows_the_code_of_the_whole_product_is_not_guessed(): void
    {
        $this->codes = [7 => 'red-1'];
        $this->sells(101, ['line_items' => [self::line(1, '900.00', ['variation_id' => 71])]]);
        $this->read();
        $this->assertSame(['goods', null], [WooOrder::query()->sole()->why, WooGood::query()->sole()->variant_id]);
        // With a code of its own it says which one it is.
        $this->codes = [7 => 'RED'];
        $this->read();
        $this->assertSame(['made', $this->saree->id], [WooOrder::query()->sole()->state, WooGood::query()->sole()->variant_id]);
    }

    public function test_many_changes_are_read_page_by_page_and_only_once(): void
    {
        foreach (range(101, 220) as $number) {
            $this->sells($number, ['date_modified_gmt' => '2027-03-20T05:'.sprintf('%02d', intdiv($number - 100, 3)).':00']);
        }
        $this->read();
        $this->assertSame(120, Order::query()->count());
        $this->assertSame('2027-03-20T05:40:00', $this->woo->refresh()->read_until?->utc()->format('Y-m-d\TH:i:s'));
        $this->asked = [];
        $this->read();
        $this->assertCount(1, $this->asked);
        $this->assertSame(['2027-03-20T05:38:00', 'true'], [$this->asked[0]['modified_after'] ?? null, $this->asked[0]['dates_are_gmt'] ?? null]);
    }

    public function test_what_does_not_fit_into_one_turn_goes_on_at_once(): void
    {
        foreach (range(101, 160) as $number) {
            $this->sells($number, ['date_modified_gmt' => '2027-03-20T05:'.sprintf('%02d', $number - 101).':00']);
        }
        $this->silentFrom = 2;
        $this->read();
        $this->assertSame([50, 0], [Order::query()->count(), $this->woo->refresh()->fails]);
        $this->assertCount(1, DB::select('select * from woo_due(10)'));
        $this->silentFrom = null;
        $this->read();
        $this->assertSame(60, Order::query()->count());
        // Without any progress it counts as a miss.
        $this->silentFrom = 1;
        $this->read();
        $this->assertSame(1, $this->woo->refresh()->fails);
    }

    public function test_an_order_that_changes_while_others_are_read_hides_none_of_them(): void
    {
        foreach (range(101, 220) as $number) {
            $this->sells($number, ['date_modified_gmt' => '2027-03-20T05:'.sprintf('%02d:%02d', intdiv($number - 100, 60), ($number - 100) % 60)]);
        }
        // Between two answers the first one is finished there, and everything behind it moves up.
        $this->then = function (): void {
            $this->there[101] = ['status' => 'completed', 'date_modified_gmt' => '2027-03-20T05:30:00'] + $this->there[101];
        };
        $this->read();
        $this->assertSame([120, 120], [Order::query()->count(), WooOrder::query()->where('state', 'made')->count()]);
        $this->assertSame('completed', WooOrder::query()->where('number', 101)->sole()->there);
        $this->assertSame([null, '05:30:00'], [$this->woo->refresh()->read_mark, $this->woo->read_until?->utc()->format('H:i:s')]);
    }

    public function test_more_orders_of_one_second_than_fit_into_an_answer_or_a_turn_are_all_read(): void
    {
        $this->woo->update(['first_after' => 5000, 'read_until' => '2027-03-20 05:00:00+00']);
        // A plugin touched all of their old orders at once, and a new one came after that.
        foreach (range(1, 2100) as $number) {
            $this->there[$number] = ['id' => $number, 'status' => 'completed', 'date_modified_gmt' => '2027-03-20T05:00:30', 'line_items' => []];
        }
        $this->sells(5001, ['date_modified_gmt' => '2027-03-20T05:00:31']);
        // One of them is changed once more in the middle.
        $this->then = function (): void {
            $this->then = function (): void {
                $this->there[3]['date_modified_gmt'] = '2027-03-20T05:00:40';
            };
        };
        $this->read();
        $this->assertSame([0, 0], [Order::query()->count(), $this->woo->refresh()->fails]);
        $this->assertCount(1, DB::select('select * from woo_due(10)'));
        $this->read();
        $this->assertSame([1, null, '05:00:40'], [Order::query()->count(), $this->woo->refresh()->read_mark, $this->woo->read_until?->utc()->format('H:i:s')]);
        $this->assertLessThan(60, count($this->asked));
    }

    public function test_one_product_without_an_answer_holds_up_only_its_own_orders(): void
    {
        $this->broken = [7];
        $this->sells(101, ['line_items' => [self::line(1, '900.00', ['variation_id' => 71])]]);
        $this->sells(102, ['line_items' => [self::line(1, '900.00', ['product_id' => 8])]]);
        $this->read();
        $row = WooOrder::query()->where('number', 101)->sole();
        $this->assertSame(['waits', 'silent', 1, 0], [$row->state, $row->why, Order::query()->count(), $this->woo->refresh()->fails]);
        $this->broken = [];
        $this->read();
        $this->assertSame(['made', 2], [$row->refresh()->state, Order::query()->count()]);
    }

    public function test_a_site_that_can_not_leave_out_old_orders_is_not_read_for_ever(): void
    {
        $this->woo->update(['read_until' => '2027-03-20 09:00:00+00']);
        $old = array_map(fn (int $number) => ['id' => $number, 'status' => 'completed', 'date_modified_gmt' => '2027-03-20T05:00:00'], range(1, 50));
        $this->always = $old;
        $this->read();
        $this->assertSame(1, $this->woo->refresh()->fails);
    }

    public function test_a_knock_makes_it_sooner_and_the_clock_gives_it_to_one_worker(): void
    {
        $this->assertSame([], DB::select('select * from woo_due(10)'));
        $this->call('POST', '/hooks/woo/'.str_repeat('d', 40), server: ['HTTP_X-WC-Webhook-Signature' => base64_encode(hash_hmac('sha256', '{"id":101}', 's', true))], content: '{"id":101}')->assertOk();
        $this->enter();
        $this->assertCount(1, DB::select('select * from woo_due(10)'));
        $this->assertSame([], DB::select('select * from woo_due(10)'));
    }

    public function test_it_stops_when_the_keys_are_not_taken_for_an_hour(): void
    {
        $this->status = 401;
        foreach (range(1, 5) as $ignored) {
            $this->read();
        }
        $this->assertSame(['on', 5], [$this->woo->refresh()->state, $this->woo->fails]);
        $this->status = 200;
        $this->read();
        $this->assertSame(0, $this->woo->refresh()->fails);
        $this->status = 401;
        foreach (range(1, 6) as $ignored) {
            $this->read();
        }
        $this->assertSame(['stopped', 'refused'], [$this->woo->refresh()->state, $this->woo->fault]);
        $this->asked = [];
        $this->read();
        $this->assertSame([], $this->asked);
    }

    public function test_an_order_with_a_day_still_to_come_hides_no_other(): void
    {
        foreach (range(101, 170) as $number) {
            $this->sells($number, ['date_modified_gmt' => '2031-01-01T00:00:00', 'line_items' => []]);
        }
        $this->sells(200);
        $this->read();
        $this->assertSame('2027-03-20 05:00:00', $this->woo->refresh()->read_until?->utc()->format('Y-m-d H:i:s'));
        $this->sells(201, ['date_modified_gmt' => '2027-03-20T05:10:00']);
        $this->read();
        $this->assertSame(2, Order::query()->count());
    }

    /** @return array<string, array{bool}> */
    public static function times(): array
    {
        return ['one after the other' => [false], 'all in the same second' => [true]];
    }

    #[DataProvider('times')]
    public function test_an_order_that_their_site_can_not_open_does_not_end_the_reading(bool $same): void
    {
        foreach (range(1, 60) as $n) {
            $this->sells(100 + $n, ['date_modified_gmt' => '2027-03-20T05:0'.($same ? '0:00' : intdiv($n, 60).sprintf(':%02d', $n % 60)), 'line_items' => []]);
        }
        $this->leftOut = 110;
        $this->read();
        $this->assertSame(59, WooOrder::query()->count());
        $this->assertNull($this->woo->refresh()->read_mark);
    }

    public function test_a_site_that_can_not_go_on_from_the_middle_is_not_read_for_ever(): void
    {
        foreach (range(101, 220) as $number) {
            $this->sells($number, ['line_items' => []]);
        }
        $this->knowsOffset = false;
        foreach ([1, 2] as $fails) {
            $this->asked = [];
            $this->read();
            $this->assertSame($fails, $this->woo->refresh()->fails);
            $this->assertLessThan(20, count($this->asked));
        }
        // It was only for a while: nothing is lost.
        $this->knowsOffset = true;
        $this->read();
        $this->assertSame([120, 0, null], [WooOrder::query()->count(), $this->woo->refresh()->fails, $this->woo->read_mark]);
    }
}
