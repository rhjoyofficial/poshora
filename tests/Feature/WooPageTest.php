<?php

namespace Tests\Feature;

use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Shops\Actions\CreateShop;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Modules\Woo\Actions\JoinWoo;
use App\Modules\Woo\Jobs\CheckWoo;
use App\Modules\Woo\Jobs\ReadWoo;
use App\Modules\Woo\Jobs\ReadWooGoods;
use App\Modules\Woo\Models\WooGood;
use App\Modules\Woo\Models\WooOrder;
use App\Modules\Woo\Models\WooShop;
use App\Modules\Woo\PracticeWoo;
use App\Support\Audit\AuditLog;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as Sent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Page;
use Tests\PlanCase;
use Tests\WooThere;

/** What the seller sees and presses on the pages of the joined shop. */
final class WooPageTest extends PlanCase
{
    use WooThere;

    private const HOME = '/s/rongdhonu/woo';

    protected function setUp(): void
    {
        parent::setUp();
        $this->openWoo();
        $this->actingAs($this->owner);
    }

    /** @param array<string, mixed> $more */
    private function good(int $product, array $more = []): WooGood
    {
        return WooGood::query()->create(['address' => 'https://old.example', 'product' => $product, 'kind' => 0, 'name' => "Good $product", ...$more]);
    }

    public function test_orders_that_wait_are_shown_with_the_reason_and_can_be_laid_aside(): void
    {
        $this->sells(101, ['line_items' => [self::line(1, '900.00', ['product_id' => 9, 'sku' => '', 'name' => 'Blue'])]]);
        $this->sells(102, ['billing' => $this->person1(['phone' => '12'])]);
        $this->sells(103, ['status' => 'pending']);
        $this->read();
        $this->get(self::HOME)->assertInertia(fn (Page $page) => $page->component('woo/index')->where('waiting.count', 2)
            ->where('waiting.rows.0.why', 'buyer')->where('waiting.rows.1.why', 'goods')->where('waiting.rows.1.missing', ['Blue'])->where('waiting.rows.1.url', 'https://old.example/wp-admin/post.php?post=101&action=edit')
            ->where('counts.open', 1)->where('woo.state', 'on')->missing('woo.keys'));
        $this->get('/s/rongdhonu')->assertInertia(fn (Page $page) => $page->where('work.woo', ['waits' => 2, 'ended' => 0, 'stopped' => false])->where('work.any', true));

        $this->enter();
        $row = WooOrder::query()->where('number', 101)->sole();
        $this->post(self::HOME."/orders/$row->id")->assertRedirect();
        $this->enter();
        $this->assertSame(['left', []], [$row->refresh()->state, $row->goods]);
        $this->read();
        $this->assertSame([0, 'left'], [Order::query()->count(), $row->refresh()->state]);
    }

    public function test_a_person_says_which_product_it_is_and_the_order_comes(): void
    {
        $this->sells(101, ['line_items' => [self::line(1, '900.00', ['product_id' => 9, 'sku' => '', 'name' => 'Blue'])]]);
        $this->read();
        $good = WooGood::query()->sole();
        $this->get(self::HOME.'/goods')->assertInertia(fn (Page $page) => $page->component('woo/goods')->where('tab', 'open')->where('rows.0.name', 'Blue')->where('rows.0.ours', null));
        $this->post(self::HOME."/goods/$good->id", ['variant' => 999999])->assertSessionHasErrors('variant');
        $this->post(self::HOME."/goods/$good->id", ['variant' => $this->saree->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->enter();
        $this->assertCount(1, DB::select('select * from woo_due(10)'));
        $this->read();
        $this->assertSame('woo', Order::query()->sole()->source);
        $this->get(self::HOME.'/goods?tab=all')->assertInertia(fn (Page $page) => $page->where('rows.0.here', 49)->where('rows.0.ours.name', $this->saree->product->name));
    }

    public function test_none_of_ours_stays_so_although_the_code_is_the_same(): void
    {
        $good = $this->good(7, ['sku' => 'RED-1', 'variant_id' => $this->saree->id]);
        $this->post(self::HOME."/goods/$good->id", ['variant' => null])->assertRedirect()->assertSessionHasNoErrors();
        $this->enter();
        $this->list = [['id' => 7, 'name' => 'Red', 'type' => 'simple', 'sku' => 'RED-1', 'manage_stock' => true, 'stock_quantity' => 3]];
        app()->call([new ReadWooGoods($this->shop->id, $this->woo->id), 'handle']);
        $this->sells(101);
        $this->read();
        $this->assertSame([null, 0], [$good->refresh()->variant_id, Order::query()->count()]);
        $this->assertSame('goods', WooOrder::query()->sole()->why);
    }

    public function test_stock_is_switched_on_only_after_the_goods_are_known(): void
    {
        $this->stock = [7 => 3];
        $good = $this->good(7, ['variant_id' => $this->saree->id, 'there' => 3, 'sent' => 50]);
        $fresh = Variant::query()->create(['product_id' => $this->saree->product_id, 'option1' => 'M', 'price' => 100]);
        $this->good(8, ['variant_id' => $fresh->id, 'there' => 9]);
        $this->post(self::HOME.'/stock', ['on' => true])->assertStatus(409);
        $this->enter();
        $this->woo->update(['listed_at' => now()]);
        $this->get(self::HOME)->assertInertia(fn (Page $page) => $page->where('counts', ['open' => 0, 'changes' => 1, 'empties' => 0, 'trouble' => 0, 'all' => 2]));
        $this->get(self::HOME.'/goods?tab=all')->assertInertia(fn (Page $page) => $page->where('rows.0.here', null)->where('rows.0.there', 9)->where('rows.1.here', 50));
        $this->post(self::HOME.'/stock', ['on' => true])->assertRedirect();
        $this->enter();
        $this->assertNull($good->refresh()->sent);
        $this->read();
        $this->assertSame([[7, 50]], $this->puts);
        $this->post(self::HOME.'/stock', ['on' => false])->assertRedirect();
        $this->enter();
        $this->assertFalse($this->woo->refresh()->stock_on);
        $this->assertSame(['woo.stock_on', 'woo.stock_off'], DB::table('audit_entries')->where('action', 'like', 'woo.stock%')->orderBy('id')->pluck('action')->all());
    }

    public function test_an_order_that_ended_there_is_shown_while_it_is_open_here(): void
    {
        $this->sells(101, ['date_paid_gmt' => '2027-03-20T05:00:00']);
        $this->read();
        $order = Order::query()->sole();
        $this->get("/s/rongdhonu/orders/$order->id")->assertInertia(fn (Page $page) => $page->where('order.woo.paid', true)->where('order.woo.ended', false)->where('order.woo.shown', '#101'));
        $this->get(self::HOME)->assertInertia(fn (Page $page) => $page->where('ended', []));
        $this->there[101] = ['status' => 'cancelled', 'date_modified_gmt' => '2027-03-20T08:00:00'] + $this->there[101];
        $this->read();
        $this->get(self::HOME)->assertInertia(fn (Page $page) => $page->where('ended', [['id' => $order->id, 'number' => $order->number, 'shown' => '#101']]));
        $this->post("/s/rongdhonu/orders/$order->id/move", ['to' => OrderState::Cancelled->value, 'seen' => $order->version])->assertRedirect()->assertSessionHasNoErrors();
        $this->get(self::HOME)->assertInertia(fn (Page $page) => $page->where('ended', []));
    }

    public function test_joined_again_after_a_stop_brings_what_was_made_in_between(): void
    {
        $this->woo->update(['state' => 'stopped', 'fault' => 'refused', 'read_until' => '2027-03-20 05:00:00+00', 'stock_on' => true]);
        $this->post(self::HOME, ['address' => 'old.example'])->assertRedirect();
        $this->enter();
        $again = WooShop::query()->sole();
        $this->assertSame(['asked', 100, '2027-03-20 05:00:00', true], [$again->state, $again->first_after, $again->read_until?->utc()->format('Y-m-d H:i:s'), $again->stock_on]);
        // Another shop begins at its own beginning.
        (new JoinWoo(app(AuditLog::class)))($this->shop, 'https://new.example');
        $this->assertSame([null, null, false], [WooShop::query()->sole()->first_after, WooShop::query()->sole()->read_until, WooShop::query()->sole()->refresh()->stock_on]);
    }

    public function test_joining_again_that_nobody_finishes_forgets_nothing(): void
    {
        $begin = function (): WooShop {
            $this->post(self::HOME, ['address' => 'old.example'])->assertRedirect();
            $this->enter();

            return WooShop::query()->sole();
        };
        $is = function (): array {
            $one = WooShop::query()->sole();

            return [$one->state, $one->fault, $one->keys, $one->first_after, $one->read_until?->utc()->format('H:i:s'), $one->stock_on];
        };
        $was = ['stopped', 'refused', null, 100, '05:00:00', true];
        $this->woo->update(['state' => 'stopped', 'fault' => 'silent', 'read_until' => '2027-03-20 05:00:00+00', 'stock_on' => true]);
        $begin();
        DB::table('woo_shops')->update(['back_until' => DB::raw("now() - interval '1 second'")]);
        DB::select('select forget_woo_asks()');
        $this->assertSame($was, $is());
        // Without keys there is nothing to try.
        $this->post(self::HOME.'/again')->assertStatus(409);
        $this->get(self::HOME)->assertOk()->assertInertia(fn (Page $page) => $page->where('woo.fault', 'refused')->where('woo.was_joined', true));
        $this->enter();
        $begin();
        $this->delete(self::HOME)->assertRedirect();
        $this->enter();
        $this->assertSame($was, $is());
        // From there the link can be ended for good.
        $this->delete(self::HOME)->assertRedirect();
        $this->enter();
        $this->assertSame(0, WooShop::query()->count());
    }

    public function test_asks_now_and_tries_again_after_a_stop(): void
    {
        $this->woo->update(['goods_at' => now()]);
        $this->post(self::HOME.'/again')->assertRedirect();
        $this->enter();
        $this->assertNull($this->woo->refresh()->goods_at);
        $this->assertCount(1, DB::select('select * from woo_due(10)'));
        $this->woo->update(['state' => 'stopped', 'fault' => 'silent']);
        $this->post(self::HOME.'/again')->assertRedirect();
        $this->enter();
        $this->assertSame('checks', $this->woo->refresh()->state);
        Queue::assertPushed(CheckWoo::class, 1);
    }

    public function test_who_may_do_what(): void
    {
        $manager = $this->person('+8801712000005', 'Rina');
        $this->seat($this->shop, $manager, Role::Manager);
        $staff = $this->person('+8801712000006', 'Mina');
        $this->seat($this->shop, $staff, Role::OrderStaff);
        $good = $this->good(7);
        $this->actingAs($staff)->get(self::HOME)->assertForbidden();
        $this->post(self::HOME."/goods/$good->id", ['variant' => null])->assertForbidden();
        $this->actingAs($manager)->get(self::HOME)->assertInertia(fn (Page $page) => $page->where('is_owner', false));
        $this->post(self::HOME, ['address' => 'old.example'])->assertForbidden();
        $this->delete(self::HOME)->assertForbidden();
        $this->post(self::HOME."/goods/$good->id", ['variant' => $this->saree->id])->assertRedirect();
        $this->enter();
        $this->woo->update(['state' => 'stopped', 'fault' => 'silent']);
        $this->post(self::HOME.'/again')->assertForbidden();
        $this->post(self::HOME.'/stock', ['on' => true])->assertStatus(409);

        // Rows of another shop are not there.
        $this->enter();
        $theirs = $this->person('+8801712000007', 'Other');
        $other = app(CreateShop::class)($theirs, 'Other', 'other-shop');
        $this->actingAs($theirs)->post("/s/$other->slug/woo/goods/$good->id", ['variant' => null])->assertStatus(409);
        config(['poshora.woo' => 'off']);
        $this->get("/s/$other->slug/woo")->assertNotFound();
    }

    public function test_their_site_cannot_send_more_than_was_asked_for(): void
    {
        Http::swap(new Factory);
        Http::fake(fn (Sent $sent) => str_contains($sent->url(), '/variations')
            ? Http::response(array_map(fn (int $i) => ['id' => 1000 + $i, 'sku' => '', 'attributes' => []], range(1, 300)))
            : Http::response(array_map(fn (int $i) => ['id' => $i, 'name' => "Good $i", 'type' => $i === 1 ? 'variable' : 'simple'], range(1, 500))));
        app()->call([new ReadWooGoods($this->shop->id, $this->woo->id), 'handle']);
        $this->enter();
        $this->assertSame(109, WooGood::query()->count());
    }

    public function test_switched_off_for_all_nothing_is_asked_any_more(): void
    {
        $this->sells(101);
        WooShop::query()->whereKey($this->woo->id)->update(['next_at' => WooShop::now()]);
        $read = collect(app(Schedule::class)->events())->first(fn (Event $one) => $one->description === 'read-woo') ?? $this->fail('There is no such clock.');
        config(['poshora.woo' => 'off']);
        $read->run($this->app);
        Queue::assertNotPushed(ReadWoo::class);
        foreach ([new ReadWoo($this->shop->id, $this->woo->id), new ReadWooGoods($this->shop->id, $this->woo->id)] as $job) {
            app()->call([$job, 'handle']);
        }
        $this->woo->update(['state' => 'checks']);
        app()->call([new CheckWoo($this->shop->id, $this->woo->id), 'handle']);
        Http::assertNothingSent();
        $this->enter();
        $this->assertSame([0, 'checks'], [Order::query()->count(), $this->woo->refresh()->state]);

        $this->woo->update(['state' => 'on']);
        config(['poshora.woo' => 'real']);
        $read->run($this->app);
        Queue::assertPushed(ReadWoo::class, 1);
    }

    public function test_the_practice_shop_works_only_where_nothing_is_real(): void
    {
        WooShop::query()->delete();
        $this->post(self::HOME.'/practice', ['what' => 'join'])->assertNotFound();
        config(['poshora.woo' => 'practice']);
        $run = function (): WooShop {
            $this->enter();
            $woo = WooShop::query()->sole();
            app()->call([new CheckWoo($this->shop->id, $woo->id), 'handle']);
            app()->call([new ReadWoo($this->shop->id, $woo->id), 'handle']);
            app()->call([new ReadWooGoods($this->shop->id, $woo->id), 'handle']);
            $this->enter();

            return $woo->refresh();
        };
        $this->post(self::HOME.'/practice', ['what' => 'join'])->assertRedirect();
        $this->assertSame('on', $run()->state);
        $this->post(self::HOME.'/practice', ['what' => 'buy'])->assertRedirect();
        $this->post(self::HOME.'/practice', ['what' => 'strange'])->assertRedirect();
        $run();
        $this->assertSame([1, 1], [Order::query()->where('source', 'woo')->count(), WooOrder::query()->where('why', 'goods')->count()]);
        $this->post(self::HOME.'/stock', ['on' => true])->assertRedirect();
        $run();
        $this->assertSame(49, WooGood::query()->where('variant_id', $this->saree->id)->sole()->there);
        $this->delete(self::HOME)->assertRedirect();
        $this->app['env'] = 'production';
        $this->assertFalse(PracticeWoo::is(PracticeWoo::ADDRESS) || WooShop::isOffered());
        $this->app['env'] = 'testing';
    }
}
