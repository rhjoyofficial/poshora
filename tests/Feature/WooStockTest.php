<?php

namespace Tests\Feature;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Models\Order;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Modules\Woo\Jobs\ReadWooGoods;
use App\Modules\Woo\Models\WooGood;
use App\Modules\Woo\Models\WooOrder;
use App\Modules\Woo\Models\WooShop;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\PlanCase;
use Tests\WooThere;

/** The free pieces there are the free pieces here, less what was sold there and is not held here yet. */
final class WooStockTest extends PlanCase
{
    use WooThere;

    private WooGood $good;

    protected function setUp(): void
    {
        parent::setUp();
        $this->openWoo();
        $this->stock = [7 => 3];
        $this->good = WooGood::query()->create(['address' => 'https://old.example', 'product' => 7, 'kind' => 0, 'name' => 'Red', 'sku' => 'RED-1', 'variant_id' => $this->saree->id]);
        $this->woo->update(['stock_on' => true]);
    }

    public function test_nothing_is_sent_until_the_seller_says_so(): void
    {
        $this->woo->update(['stock_on' => false]);
        $this->read();
        $this->assertSame([[], 3], [$this->puts, $this->stock[7]]);
        $this->woo->update(['stock_on' => true]);
        $this->read();
        $this->assertSame([[[7, 50]], [50, 50, false]], [$this->puts, [$this->good->refresh()->sent, $this->good->there, $this->good->trouble]]);
        // Equal on both sides: nothing to say.
        $this->read();
        $this->assertCount(1, $this->puts);
    }

    public function test_a_sale_there_is_read_before_our_number_is_sent(): void
    {
        $this->read();
        // Their shop takes two off by itself. Nobody here has confirmed it, so here 50 are still free.
        $this->sells(101);
        $this->stock[7] = 48;
        $this->read();
        $order = Order::query()->sole();
        $this->assertSame([48, 50], [$this->stock[7], $this->saree->refresh()->free()]);

        $this->move($order, 'confirmed');
        $this->read();
        $this->assertSame([48, 48], [$this->stock[7], $this->saree->refresh()->free()]);
        // And a sale here.
        app(StockBook::class)->move($this->saree->id, Kind::Damaged, -5);
        $this->read();
        $this->assertSame(43, $this->stock[7]);

        // Cancelled there: they put two back by themselves, which we do not want before somebody here says so.
        $this->there[101] = ['status' => 'cancelled', 'date_modified_gmt' => '2027-03-20T07:00:00'] + $this->there[101];
        $this->stock[7] = 45;
        $this->read();
        $this->assertSame(43, $this->stock[7]);
        $this->move($order->refresh(), 'cancelled');
        $this->read();
        $this->assertSame(45, $this->stock[7]);
    }

    public function test_an_order_that_waits_keeps_its_pieces(): void
    {
        $this->sells(101, ['billing' => $this->person1(['phone' => '123'])]);
        $this->sells(102, ['status' => 'sent-by-bike']);
        $this->read();
        $this->assertSame([46, [$this->saree->id => 2]], [$this->stock[7], WooOrder::query()->where('number', 101)->sole()->goods]);
        foreach ([101, 102] as $number) {
            $this->there[$number] = ['status' => 'cancelled', 'date_modified_gmt' => '2027-03-20T07:00:00'] + $this->there[$number];
        }
        $this->read();
        $this->assertSame(50, $this->stock[7]);
    }

    public function test_an_old_order_that_is_cancelled_there_changes_their_number_too(): void
    {
        $this->read();
        $this->stock[7] = 52;
        $this->sells(55, ['status' => 'cancelled', 'date_modified_gmt' => '2027-03-20T09:00:00']);
        $this->read();
        $this->assertSame([50, 0], [$this->stock[7], WooOrder::query()->count()]);
        // The same news once more is no news.
        $this->puts = [];
        $this->read();
        $this->assertSame([], $this->puts);
    }

    public function test_nothing_is_sent_while_orders_are_still_unread(): void
    {
        foreach (range(101, 160) as $number) {
            $this->sells($number, ['line_items' => [self::line(1, '900.00')], 'date_modified_gmt' => '2027-03-20T05:'.sprintf('%02d', $number - 101).':00']);
        }
        $this->silentFrom = 2;
        $this->read();
        $this->assertSame([50, []], [Order::query()->count(), $this->puts]);
        $this->silentFrom = null;
        $this->read();
        // 60 were sold of 50: never less than nothing.
        $this->assertSame([[7, 0]], $this->puts);
    }

    public function test_what_is_not_counted_or_sold_without_stock_is_left_alone(): void
    {
        $fresh = Variant::query()->create(['product_id' => $this->saree->product_id, 'option1' => 'M', 'price' => 100]);
        $this->stock = [7 => 3, 8 => 9];
        WooGood::query()->create(['address' => 'https://old.example', 'product' => 8, 'kind' => 0, 'name' => 'New', 'variant_id' => $fresh->id]);
        $this->saree->update(['sell_without_stock' => true]);
        $this->read();
        $this->assertSame([[], [7 => 3, 8 => 9]], [$this->puts, $this->stock]);
    }

    public function test_sizes_go_to_their_product_and_what_is_gone_there_stops_nothing(): void
    {
        $this->stock = [71 => 1];
        $size = WooGood::query()->create(['address' => 'https://old.example', 'product' => 8, 'kind' => 71, 'name' => 'Red, M', 'variant_id' => $this->saree->id]);
        $this->read();
        $this->assertSame([50, false], [$this->stock[71], $size->refresh()->trouble]);
        $this->assertSame([true, null], [$this->good->refresh()->trouble, $this->good->there]);
        // Not every ten minutes, but the next day.
        $this->puts = [];
        $this->read();
        $this->assertSame([], $this->puts);
        WooGood::query()->update(['sent_at' => DB::raw("now() - interval '25 hours'")]);
        $this->read();
        $this->assertCount(2, $this->puts);
    }

    public function test_a_mad_number_or_one_bad_product_there_stops_nothing(): void
    {
        $this->stock = [7 => 1, 91 => 1];
        $this->says = 99_999_999_999;
        foreach ([[7, 0], [8, 81], [9, 91]] as [$product, $kind]) {
            WooGood::query()->updateOrCreate(['address' => 'https://old.example', 'product' => $product, 'kind' => $kind], ['name' => 'x', 'variant_id' => $this->saree->id, 'sent' => null, 'there' => null]);
        }
        $this->broken = [8];
        $this->woo->update(['stock_on' => true]);
        $this->read();
        $goods = WooGood::query()->orderBy('product')->get();
        $this->assertSame([[50, null, true], [null, null, true], [50, null, true]], $goods->map(fn (WooGood $one) => [$one->sent, $one->there, $one->trouble])->all());
        $this->assertSame([0, 50], [$this->woo->refresh()->fails, $this->stock[91]]);
    }

    public function test_a_change_here_makes_it_their_turn(): void
    {
        DB::statement('set constraints all immediate');
        $due = fn (): int => count(DB::select('select * from woo_due(10)'));
        // The first pieces were put on the shelf a moment ago.
        $this->assertSame(1, $due());
        app(StockBook::class)->move($this->saree->id, Kind::Damaged, -1);
        $first = $due();
        $this->assertSame([1, 0], [$first, $due()]);
        // Goods that are not sold there do not matter, and neither does anything while the numbers are not kept.
        $other = Variant::query()->create(['product_id' => $this->saree->product_id, 'option1' => 'L', 'price' => 100]);
        app(StockBook::class)->move($other->id, Kind::Opening, 5);
        $this->assertCount(0, DB::select('select * from woo_due(10)'));
        $this->woo->update(['stock_on' => false]);
        app(StockBook::class)->move($this->saree->id, Kind::Damaged, -1);
        $this->assertCount(0, DB::select('select * from woo_due(10)'));
    }

    public function test_only_one_reads_at_a_time(): void
    {
        WooShop::query()->update(['busy_until' => DB::raw("now() + interval '1 minute'")]);
        $this->read();
        $this->assertSame([[], 1], [$this->asked, count(DB::select('select * from woo_due(10)'))]);
        WooShop::query()->update(['busy_until' => DB::raw("now() - interval '1 second'")]);
        $this->read();
        $this->assertNotSame([], $this->asked);
        $this->assertNull($this->woo->refresh()->busy_until);
    }

    public function test_their_list_of_goods_is_read_once_a_day_and_matched_by_code(): void
    {
        $green = Variant::query()->create(['product_id' => Product::query()->create(['name' => 'Green', 'status' => 'live'])->id, 'price' => 100, 'sku' => 'GR-M']);
        $this->list = [
            ['id' => 7, 'name' => 'Red &amp; white', 'type' => 'simple', 'sku' => 'red-1', 'manage_stock' => true, 'stock_quantity' => 3],
            ['id' => 8, 'name' => 'Green', 'type' => 'variable', 'sku' => 'RED-1', 'manage_stock' => false, 'stock_quantity' => null],
            ['id' => 9, 'name' => 'Red again', 'type' => 'simple', 'sku' => ' Red-1 ', 'manage_stock' => false, 'stock_quantity' => 8],
            ['id' => 10, 'name' => 'A set', 'type' => 'grouped', 'sku' => 'RED-1'],
            'nonsense', ['id' => '12; drop', 'name' => 'x'],
            ...array_map(fn (int $i) => ['id' => $i, 'name' => "Cap $i", 'type' => 'simple', 'sku' => '', 'manage_stock' => false], range(20, 25)),
        ];
        $this->sizes = [8 => [
            ['id' => 81, 'sku' => 'GR-M', 'attributes' => [['name' => 'Size', 'option' => 'M']], 'manage_stock' => 'parent', 'stock_quantity' => 4],
            ['id' => 82, 'sku' => 'RED-1', 'attributes' => [['name' => 'Size', 'option' => 'L']], 'manage_stock' => true, 'stock_quantity' => 6],
        ]];
        $this->read();
        $this->read();
        Queue::assertPushed(ReadWooGoods::class, 1);
        app()->call([new ReadWooGoods($this->shop->id, $this->woo->id), 'handle']);
        Queue::assertPushed(ReadWooGoods::class, fn (ReadWooGoods $job) => $job->page === 2);
        app()->call([new ReadWooGoods($this->shop->id, $this->woo->id, 2), 'handle']);
        $this->enter();
        $found = WooGood::query()->orderBy('product')->orderBy('kind')->get()->map(fn (WooGood $good) => [$good->product, $good->kind, $good->name, $good->variant_id, $good->there])->all();
        $this->assertSame([[7, 0, 'Red & white', $this->saree->id, 3], [8, 81, 'Green, M', $green->id, null], [8, 82, 'Green, L', null, 6]], array_slice($found, 0, 3));
        $this->assertSame([9, 0, 'Red again', $this->saree->id, null], $found[3]);
        $this->assertCount(10, $found);

        // What a person chose is not changed by the next reading.
        WooGood::query()->where('kind', 82)->update(['variant_id' => $green->id, 'by_hand' => true]);
        app()->call([new ReadWooGoods($this->shop->id, $this->woo->id), 'handle']);
        $this->enter();
        $this->assertSame($green->id, WooGood::query()->where('kind', 82)->sole()->variant_id);
    }

    private function move(Order $order, string $step): void
    {
        $this->actingAs($this->owner)->post("/s/rongdhonu/orders/$order->id/move", ['to' => $step, 'version' => $order->version, 'seen' => $order->version])->assertRedirect()->assertSessionHasNoErrors();
        $this->enter();
    }

    public function test_products_that_break_their_answer_keep_no_other_from_its_number(): void
    {
        // Forty bad ones with sizes come first, and among the whole ones one is bad.
        $this->broken = [...range(11, 50), 8];
        $rows = array_map(fn (int $product) => [$product, $product * 10], range(11, 51));
        foreach ([...$rows, [7, 0], [8, 0], [9, 0]] as [$product, $kind]) {
            WooGood::query()->updateOrCreate(['address' => 'https://old.example', 'product' => $product, 'kind' => $kind], ['name' => 'x', 'variant_id' => $this->saree->id, 'sent' => null]);
            $this->stock[$kind ?: $product] = 3;
        }
        $this->read();
        $this->assertSame([50, 3, 50, 3], [$this->stock[7], $this->stock[8], $this->stock[9], $this->stock[510]]);
        $this->read();
        $this->assertSame(50, $this->stock[510]);
        $this->assertSame(['on', 0], [$this->woo->refresh()->state, $this->woo->fails]);
        $this->assertEqualsCanonicalizing([8, ...range(11, 50)], WooGood::query()->where('trouble', true)->pluck('product')->all());
        // When it is good again over there, it goes.
        $this->broken = [];
        $this->read();
        $this->assertSame([50, 50, 0], [$this->stock[8], $this->stock[110], WooGood::query()->where('trouble', true)->count()]);
    }
}
