<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Bin\BinKind;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Actions\PlaceOrder;
use App\Modules\Orders\Actions\TakePayment;
use App\Modules\Orders\Actions\WriteOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Coupon;
use App\Modules\Orders\Models\Customer;
use App\Modules\Orders\Models\FollowUp;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\StaffOrder;
use App\Modules\Shopfront\Models\LandingPage;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Page;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** What is thrown away is out of every list, comes back whole, and is gone after thirty days. */
final class BinTest extends TestCase
{
    private const AT = '/s/rongdhonu';

    private const BUYERS = 'http://rongdhonu.poshora.test';

    private User $owner;

    private Shop $mine;

    private Variant $sari;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('photos');
        $this->owner = $this->person();
        $this->mine = $this->shop($this->owner);
        $this->inShop(function (): void {
            $this->mine->update(['status' => 'live']);
            ShopFront::mine()->update(['delivery_dhaka' => 7000, 'delivery_outside' => 13000]);
            $this->sari = $this->thing('Tangail saree', 5);
        });
        $this->actingAs($this->owner);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function inShop(callable $work, ?Shop $shop = null): mixed
    {
        return app(Tenant::class)->run($shop ?? $this->mine, $work);
    }

    private function thing(string $name, int $pieces = 0): Variant
    {
        $product = Product::query()->create(['name' => $name, 'status' => 'live']);
        $variant = Variant::query()->create(['product_id' => $product->id, 'price' => 100000, 'sku' => Str::upper(Str::random(6))]);
        $pieces > 0 && app(StockBook::class)->move($variant->id, Kind::Opening, $pieces);

        return $variant;
    }

    /** @param list<string> $steps */
    private function order(array $steps = [], string $phone = '+8801819336200'): Order
    {
        return $this->inShop(function () use ($steps, $phone): Order {
            $order = app(WriteOrder::class)->take(new StaffOrder(new Buyer('Labonee Akter', $phone, 'House 14, Dhanmondi', 'dhaka', null, null), Basket::of([$this->sari->id => 1]), null, 0, 107000), 'hand', (string) Str::uuid());
            foreach ($steps as $step) {
                $order = app(MoveOrder::class)($order->id, OrderState::from($step), $order->version, true);
            }

            return $order;
        });
    }

    private function bin(BinKind $kind, int $id, ?int $seen = null): void
    {
        $this->post(self::AT."/bin/$kind->value/$id", ['seen' => $seen])->assertSessionHasNoErrors()->assertRedirect();
    }

    /**
     * What a buyer gets. After it, addresses without a name are the seller's again.
     *
     * @return TestResponse<Response>
     */
    private function buyers(string $path): TestResponse
    {
        $page = $this->get(self::BUYERS.$path);
        app('url')->setRequest(Request::create((string) config('app.url')));

        return $page;
    }

    /** Sets the clock of one thing in the bin back. */
    private function since(string $table, int $id, string $ago): void
    {
        $this->assertSame(1, $this->inShop(fn () => DB::update("update $table set binned_at = now() - interval '$ago' where id = ?", [$id])));
    }

    /** @return list<string> */
    private function clock(): array
    {
        app(Tenant::class)->forget();

        return array_column(DB::select('select path from forget_binned(200) as path'), 'path');
    }

    public function test_an_order_leaves_every_list_and_comes_back_whole(): void
    {
        $order = $this->order();
        $twin = $this->order();
        $this->inShop(fn () => FollowUp::query()->create(['order_id' => $order->id, 'due_on' => now()->format('Y-m-d')]));
        $this->post(self::AT."/orders/$order->id/tags", ['names' => ['Gift']]);
        $this->get(self::AT."/orders/$twin->id")->assertInertia(fn (Page $page) => $page->has('order.around', 1)->has('order.twins', 1)->where('order.may_bin', true));

        $this->post(self::AT."/bin/orders/$order->id", ['seen' => $order->version - 1])->assertSessionHasErrors('bin');
        $this->bin(BinKind::Orders, $order->id, $this->inShop(fn () => $order->refresh()->version));

        $this->get(self::AT."/orders/$order->id")->assertNotFound();
        $this->post(self::AT."/orders/$order->id/move", ['to' => 'new', 'seen' => 3])->assertNotFound();
        $this->post(self::AT."/orders/$order->id/pay", ['amount' => '10', 'how' => 'cash', 'key' => (string) Str::uuid()])->assertNotFound();
        $this->get(self::AT.'/orders?tab=cancelled')->assertInertia(fn (Page $page) => $page->has('rows', 0)->where('counts.cancelled', 0)->where('counts.new', 1));
        $this->get(self::AT.'/orders?q=01819336200')->assertInertia(fn (Page $page) => $page->has('rows', 1));
        $this->getJson(self::AT."/find?q=$order->number")->assertJsonMissing(['id' => $order->id]);
        $this->get(self::AT."/orders/$twin->id")->assertInertia(fn (Page $page) => $page->has('order.around', 0)->has('order.twins', 0));
        $this->get(self::AT.'/orders/later')->assertInertia(fn (Page $page) => $page->has('rows', 0));
        $this->get(self::AT."/customers/$order->customer_id")->assertInertia(fn (Page $page) => $page->has('orders', 1));
        $this->get(self::AT."/orders/print?paper=label&ids=$order->id")->assertDontSee('Labonee');
        // The buyer still sees what became of it.
        $this->buyers("/o/$order->token")->assertOk();

        $this->get(self::AT.'/bin')->assertInertia(fn (Page $page) => $page->component('shops/bin')->has('rows', 1)->where('rows.0.number', $order->number)->where('kinds', ['orders', 'products', 'pages']));
        $this->post(self::AT."/bin/orders/$order->id/back")->assertRedirect(self::AT."/orders/$order->id");
        $back = $this->inShop(fn () => Order::query()->with(['tags', 'events', 'followUp', 'lines'])->findOrFail($order->id));
        $this->assertSame([OrderState::Cancelled, ['Gift'], 1], [$back->state, $back->tags->pluck('name')->all(), $back->lines->count()]);
        $this->assertNotNull($back->followUp);
        $this->assertSame(['written', 'cancelled', 'binned', 'unbinned'], $back->events->pluck('kind')->all());
        $this->post(self::AT."/orders/$order->id/move", ['to' => 'new', 'seen' => $back->version])->assertSessionHasNoErrors();
    }

    public function test_an_order_with_money_a_parcel_or_work_in_it_stays(): void
    {
        foreach ([['confirmed'], ['confirmed', 'packed', 'sent'], ['confirmed', 'packed', 'sent', 'delivered']] as $steps) {
            $order = $this->order($steps);
            $this->post(self::AT."/bin/orders/$order->id", ['seen' => $order->version])->assertSessionHasErrors('bin');
        }
        $paid = $this->order();
        $this->inShop(function () use ($paid): void {
            app(TakePayment::class)($paid->id, 5000, 'cash', null, (string) Str::uuid());
            app(TakePayment::class)($paid->id, -5000, 'cash', null, (string) Str::uuid());
            app(MoveOrder::class)($paid->id, OrderState::Cancelled, $paid->refresh()->version);
        });
        $seen = $this->inShop(fn () => $paid->refresh()->version);
        $this->post(self::AT."/bin/orders/$paid->id", ['seen' => $seen])->assertSessionHasErrors('bin');
        // Raw words to the database do not help either.
        $this->assertSame('PS011', $this->fault(fn () => DB::update('update orders set binned_at = now() where id = ?', [$paid->id])));
        $sent = $this->inShop(fn () => Order::query()->where('state', 'sent')->value('id'));
        $this->assertSame('23514', $this->fault(fn () => DB::update('update orders set binned_at = now() where id = ?', [$sent])));
        $this->assertSame('42501', $this->fault(fn () => DB::delete('delete from orders where id = ?', [$sent])));
    }

    public function test_after_thirty_days_an_order_goes_and_takes_the_buyer_along(): void
    {
        $one = $this->order();
        $regular = $this->order(phone: '+8801712345678');
        $this->order(phone: '+8801712345678');
        foreach ([$one, $regular] as $order) {
            $this->bin(BinKind::Orders, $order->id, $order->version);
        }
        $this->since('orders', $one->id, '29 days 23 hours 59 minutes');
        $this->since('orders', $regular->id, '30 days 1 second');
        $this->clock();
        $left = fn () => $this->inShop(fn () => Order::withBinned()->pluck('id')->all());
        $this->assertContains($one->id, $left());
        $this->assertNotContains($regular->id, $left());
        $this->get(self::AT.'/bin')->assertInertia(fn (Page $page) => $page->has('rows', 1));

        $this->since('orders', $one->id, '30 days 1 minute');
        // Too late to bring it back, also before the clock has come by.
        $this->post(self::AT."/bin/orders/$one->id/back")->assertNotFound();
        $this->clock();
        $this->assertNotContains($one->id, $left());
        $this->assertSame(['+8801712345678'], $this->inShop(fn () => Customer::query()->pluck('phone')->all()));
        foreach (['order_lines', 'order_events'] as $table) {
            $this->assertSame(0, $this->inShop(fn () => DB::table($table)->whereIn('order_id', [$one->id, $regular->id])->count()), $table);
        }
        $this->buyers("/o/$one->token")->assertNotFound();
    }

    public function test_a_product_leaves_every_list_and_comes_back_hidden(): void
    {
        $this->post(self::AT."/bin/products/{$this->sari->product_id}", ['seen' => 1])->assertSessionHasErrors('bin');
        $shawl = $this->inShop(fn () => $this->thing('Red shawl'));
        $id = $shawl->product_id;
        $page = $this->inShop(fn () => LandingPage::query()->create(['product_id' => $id, 'slug' => 'shawl', 'headline' => 'Warm', 'live' => true])->refresh());
        $version = $this->inShop(fn () => Product::query()->findOrFail($id)->version);
        $this->bin(BinKind::Products, $id, $version);

        $this->get(self::AT.'/products')->assertInertia(fn (Page $page) => $page->has('products', 1)->where('counts.draft', 0)->where('counts.live', 1));
        $this->get(self::AT.'/products?tab=draft')->assertInertia(fn (Page $page) => $page->has('products', 0));
        $this->get(self::AT."/products/$id")->assertNotFound();
        $this->get(self::AT.'/stock?q=shawl')->assertInertia(fn (Page $page) => $page->has('variants', 0));
        $this->get(self::AT."/stock/$shawl->id")->assertNotFound();
        $this->getJson(self::AT.'/purchases/goods?q=shawl')->assertJsonCount(0);
        $this->getJson(self::AT.'/orders/goods?q=shawl')->assertJsonCount(0);
        foreach (["/product/$id", '/offer/shawl'] as $path) {
            $this->buyers($path)->assertNotFound();
        }
        $this->buyers('/products')->assertDontSee('Red shawl');
        $this->buyers('/sitemap.xml')->assertDontSee("/product/$id");
        // Pages that only name it still open.
        $this->get(self::AT.'/offers')->assertInertia(fn (Page $props) => $props->where('pages.0.state', 'no_product')->where('pages.0.product', 'Red shawl'));
        $this->get(self::AT."/offers/page/$page->id")->assertOk();
        $this->assertSame('23514', $this->fault(fn () => DB::update("update products set status = 'live' where id = ?", [$id])));

        $this->post(self::AT.'/products', ['name' => 'New one', 'status' => 'draft', 'variants' => [['price' => '10', 'sku' => $shawl->sku]], 'version' => null])
            ->assertSessionHasErrors(['variants.0.sku' => __('products.code_in_bin')]);

        $this->post(self::AT."/bin/products/$id/back")->assertRedirect(self::AT."/products/$id");
        $this->get(self::AT."/products/$id")->assertInertia(fn (Page $page) => $page->where('product.status', 'draft')->where('product.version', $version + 1));
    }

    public function test_a_product_with_a_past_stays_in_the_books_and_one_without_goes_with_its_photos(): void
    {
        [$plain, $sold] = $this->inShop(function (): array {
            $plain = $this->thing('Never sold');
            $plain->product()->firstOrFail()->photos()->create(['path' => 'aa/one', 'width' => 1, 'height' => 1]);
            app(StockBook::class)->move($this->sari->id, Kind::Damaged, -5);

            return [$plain->product_id, $this->sari->product_id];
        });
        foreach ([$plain, $sold] as $id) {
            $this->bin(BinKind::Products, $id, $this->inShop(fn () => Product::query()->findOrFail($id)->version));
            $this->since('products', $id, '31 days');
        }
        $this->get(self::AT.'/bin?kind=products')->assertInertia(fn (Page $page) => $page->has('rows', 0));
        $this->assertSame(['aa/one'], $this->clock());
        $this->assertSame([$sold], $this->inShop(fn () => Product::withBinned()->pluck('id')->all()));
        $this->assertSame([], $this->clock());

        // Goods that come back bring it to light again.
        $this->inShop(fn () => app(StockBook::class)->move($this->sari->id, Kind::Corrected, 1));
        $this->assertSame([$sold], $this->inShop(fn () => Product::query()->where('status', 'draft')->pluck('id')->all()));
    }

    public function test_a_page_in_the_bin_leaves_its_address_free(): void
    {
        $make = fn (string $headline) => $this->post(self::AT.'/offers/page', ['product_id' => $this->sari->product_id, 'headline' => $headline, 'slug' => 'eid', 'live' => true]);
        $make('First')->assertSessionHasNoErrors();
        $first = $this->inShop(fn () => LandingPage::query()->value('id'));
        $order = $this->inShop(fn () => app(PlaceOrder::class)(Basket::of([$this->sari->id => 1]), new Buyer('Rahim', '+8801712000008', 'Road 1', 'dhaka'), (string) Str::uuid(), 107000, landingId: $first));
        $this->assertSame($first, $order->landing_page_id);
        $make('Second')->assertSessionHasErrors('slug');
        $this->bin(BinKind::Pages, $first);
        $this->buyers('/offer/eid')->assertNotFound();
        $this->get(self::AT.'/offers')->assertInertia(fn (Page $page) => $page->has('pages', 0));
        $make('Second')->assertSessionHasNoErrors();
        $this->buyers('/offer/eid')->assertSee('Second');

        $this->post(self::AT."/bin/pages/$first/back")->assertSessionHasErrors('bin');
        $second = $this->inShop(fn () => LandingPage::query()->value('id'));
        $this->bin(BinKind::Pages, $second);
        $this->post(self::AT."/bin/pages/$first/back")->assertSessionHasNoErrors();
        $this->assertFalse($this->inShop(fn () => LandingPage::query()->whereKey($first)->firstOrFail()->live));

        $this->bin(BinKind::Pages, $first);
        $this->delete(self::AT."/bin/pages/$first")->assertSessionHasNoErrors();
        $this->assertNull($this->inShop(fn () => Order::query()->findOrFail($order->id)->landing_page_id));
    }

    public function test_only_the_owner_empties_it_early_and_everybody_only_what_they_may_change(): void
    {
        $order = $this->order();
        $shawl = $this->inShop(fn () => $this->thing('Red shawl'))->product_id;
        $this->bin(BinKind::Orders, $order->id, $order->version);
        $this->bin(BinKind::Products, $shawl, $this->inShop(fn () => Product::query()->findOrFail($shawl)->version));

        $as = function (Role $role): void {
            $user = $this->person('+88017120000'.(10 + (int) array_search($role, Role::cases(), true)), 'Staff');
            $this->seat($this->mine, $user, $role);
            $this->actingAs($user);
        };
        $as(Role::Packer);
        $this->get(self::AT.'/bin')->assertForbidden();
        $as(Role::OrderStaff);
        $this->get(self::AT.'/bin?kind=products')->assertInertia(fn (Page $page) => $page->where('kind', 'orders')->where('kinds', ['orders'])->where('may_empty', false));
        $this->post(self::AT."/bin/products/$shawl/back")->assertForbidden();
        $this->post(self::AT."/bin/products/{$this->sari->product_id}", ['seen' => 1])->assertForbidden();
        $this->delete(self::AT."/bin/orders/$order->id")->assertForbidden();
        $as(Role::Manager);
        $this->delete(self::AT."/bin/products/$shawl")->assertForbidden();

        $stranger = $this->person('+8801712000099', 'Karim');
        $this->shop($stranger, 'karim-store');
        $this->actingAs($stranger);
        $this->post("/s/karim-store/bin/orders/$order->id/back")->assertNotFound();
        $this->delete("/s/karim-store/bin/orders/$order->id")->assertNotFound();
        $other = Shop::query()->where('slug', 'karim-store')->firstOrFail();
        $this->assertSame('PS404', $this->fault(fn () => DB::select("select * from empty_from_bin('orders', ?)", [$order->id]), $other));

        $this->actingAs($this->owner);
        // What is not in the bin cannot be emptied out of it.
        $this->delete(self::AT."/bin/products/{$this->sari->product_id}")->assertNotFound();
        $this->assertSame('PS404', $this->fault(fn () => DB::select("select * from empty_from_bin('products', ?)", [$this->sari->product_id])));
        $this->assertSame('42501', $this->fault(fn () => DB::select("select drop_binned('orders', ?)", [$order->id])));
        $this->delete(self::AT."/bin/orders/$order->id")->assertSessionHas('note', __('bin.gone'));
        $this->delete(self::AT."/bin/products/$shawl")->assertSessionHas('note', __('bin.gone'));
        $this->assertSame(0, $this->inShop(fn () => Order::withBinned()->count() + Product::withBinned()->where('id', $shawl)->count()));
        $said = $this->inShop(fn () => DB::table('audit_entries')->where('action', 'like', 'bin.emptied%')->pluck('before')->implode(' '));
        $this->assertStringNotContainsString('Labonee', $said);
        $this->assertStringContainsString("\"number\": $order->number", $said);
    }

    public function test_emptying_a_product_the_books_need_only_hides_it(): void
    {
        $this->inShop(fn () => app(StockBook::class)->move($this->sari->id, Kind::Damaged, -5));
        $id = $this->sari->product_id;
        $this->bin(BinKind::Products, $id, $this->inShop(fn () => Product::query()->findOrFail($id)->version));
        $this->delete(self::AT."/bin/products/$id")->assertSessionHas('note', __('bin.stays'));
        $this->get(self::AT.'/bin?kind=products')->assertInertia(fn (Page $page) => $page->has('rows', 0));
        $this->assertTrue($this->inShop(fn () => Product::withBinned()->whereKey($id)->exists()));
    }

    public function test_a_coupon_is_given_back_once(): void
    {
        $coupon = $this->inShop(fn () => Coupon::query()->create(['code' => 'ABC', 'kind' => 'taka', 'value' => 100, 'use_limit' => 5]));
        $order = $this->inShop(fn () => app(PlaceOrder::class)(Basket::of([$this->sari->id => 1]), new Buyer('Rahim', '+8801712000008', 'Road 1', 'dhaka'), (string) Str::uuid(), 106900, 'ABC'));
        $this->assertSame(1, $this->inShop(fn () => (int) $coupon->refresh()->used));
        $this->bin(BinKind::Orders, $order->id, $this->inShop(fn () => $order->refresh()->version));
        $this->post(self::AT."/bin/orders/$order->id/back");
        $this->bin(BinKind::Orders, $order->id, $this->inShop(fn () => $order->refresh()->version));
        $this->assertSame(0, $this->inShop(fn () => (int) $coupon->refresh()->used));
    }

    private function fault(callable $work, ?Shop $shop = null): string
    {
        try {
            $this->inShop(fn () => DB::transaction(fn () => $work()), $shop);
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }

        return 'none';
    }

    public function test_the_code_of_a_product_that_only_the_books_need_is_free_again(): void
    {
        $code = (string) $this->sari->sku;
        $id = $this->sari->product_id;
        $new = fn (string $name) => $this->post(self::AT.'/products', ['name' => $name, 'status' => 'draft', 'variants' => [['price' => '10', 'sku' => $code]], 'version' => null]);
        $this->inShop(fn () => app(StockBook::class)->move($this->sari->id, Kind::Damaged, -5));
        $this->bin(BinKind::Products, $id, $this->inShop(fn () => Product::query()->findOrFail($id)->version));
        $new('Too early')->assertSessionHasErrors(['variants.0.sku' => __('products.code_in_bin')]);
        $this->since('products', $id, '31 days');
        $this->clock();
        $new('In time')->assertSessionHasNoErrors();

        // The same when the owner does not wait.
        $shawl = $this->inShop(fn () => $this->thing('Shawl', 1));
        $code = (string) $shawl->sku;
        $this->inShop(fn () => app(StockBook::class)->move($shawl->id, Kind::Damaged, -1));
        $this->bin(BinKind::Products, $shawl->product_id, $this->inShop(fn () => Product::query()->findOrFail($shawl->product_id)->version));
        $this->delete(self::AT."/bin/products/$shawl->product_id")->assertSessionHas('note', __('bin.stays'));
        $this->post(self::AT.'/products', ['name' => 'Again', 'status' => 'draft', 'variants' => [['price' => '10', 'sku' => $code]], 'version' => null])->assertSessionHasNoErrors();
    }
}
