<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Actions\WriteOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Coupon;
use App\Modules\Orders\Models\Customer;
use App\Modules\Orders\Models\CustomerNote;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\OrderPayment;
use App\Modules\Orders\Models\UnfinishedOrder;
use App\Modules\Orders\StaffOrder;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Page;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** Orders as the people of the shop see and change them, and as strangers try to. */
final class OrderPagesTest extends TestCase
{
    private const AT = '/s/rongdhonu';

    private const PHONE = '+8801819336200';

    private User $owner;

    private Shop $mine;

    private Variant $sari;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->person();
        $this->mine = $this->shop($this->owner);
        $this->inShop(function (): void {
            $this->mine->update(['status' => 'live']);
            ShopFront::mine()->update(['delivery_dhaka' => 7000, 'delivery_outside' => 13000]);
            $this->sari = $this->thing('Tangail saree');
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

    private function thing(string $name, int $price = 100000, int $pieces = 5, ?string $option = null): Variant
    {
        $product = Product::query()->create(['name' => $name, 'status' => 'live', 'option1_name' => $option === null ? null : 'Colour']);
        $variant = Variant::query()->create(['product_id' => $product->id, 'price' => $price, 'option1' => $option ?? '']);
        app(StockBook::class)->move($variant->id, Kind::Opening, $pieces);

        return $variant;
    }

    private function order(string $phone = self::PHONE, ?OrderState $to = null, string $name = 'Labonee Akter', ?Shop $shop = null, ?Variant $variant = null): Order
    {
        return $this->inShop(function () use ($phone, $to, $name, $variant): Order {
            $order = app(WriteOrder::class)->take(new StaffOrder(new Buyer($name, $phone, 'House 14, Dhanmondi', 'dhaka'), Basket::of([($variant ?? $this->sari)->id => 1]), null, 0, 107000), 'hand', (string) Str::uuid());
            $way = ['confirmed' => ['confirmed'], 'packed' => ['confirmed', 'packed'], 'sent' => ['confirmed', 'packed', 'sent'],
                'delivered' => ['confirmed', 'packed', 'sent', 'delivered'], 'returned' => ['confirmed', 'packed', 'sent', 'returned'], 'cancelled' => ['cancelled']];
            foreach ($way[$to->value ?? ''] ?? [] as $step) {
                $order = app(MoveOrder::class)($order->id, OrderState::from($step), $order->version, true);
            }

            return $order;
        }, $shop);
    }

    private function as(Role $role): User
    {
        $user = $this->person('+88017120000'.str_pad((string) (10 + array_search($role, Role::cases(), true)), 2, '0', STR_PAD_LEFT), 'Staff');
        $this->seat($this->mine, $user, $role);
        $this->actingAs($user);

        return $user;
    }

    /** @return array<string, mixed> */
    private function shown(string $path): array
    {
        $props = [];
        $this->get(self::AT.$path)->assertOk()->assertInertia(function (Page $page) use (&$props): void {
            $props = $page->toArray()['props'];
        });

        return $props;
    }

    /**
     * @param  array<string, mixed>  $change
     * @return array<string, mixed>
     */
    private function form(array $change = []): array
    {
        return [
            'key' => (string) Str::uuid(), 'source' => 'hand', 'name' => 'Labonee Akter', 'phone' => '01819-336200', 'address' => 'House 14, Dhanmondi',
            'area' => 'dhaka', 'note' => '', 'delivery' => '', 'lowered' => '', 'total' => 207000, 'lines' => [['id' => $this->sari->id, 'pieces' => 2]], ...$change,
        ];
    }

    /** @return TestResponse<Response> */
    private function move(Order $order, string $to, ?int $seen = null, bool $without = false): TestResponse
    {
        return $this->post(self::AT."/orders/$order->id/move", ['to' => $to, 'seen' => $seen ?? $order->version, 'without' => $without]);
    }

    private function now(Order $order): Order
    {
        return $this->inShop(fn () => Order::query()->findOrFail($order->id));
    }

    // Who may do what

    /** @return array<string, array{Role, array<string, int>}> */
    public static function roles(): array
    {
        $none = array_fill_keys(['orders', 'orders/new', 'orders/message', 'orders/goods', 'orders/unfinished', 'customers', 'orders/ID', 'orders/ID/change', 'orders/print?ids=ID', 'orders/print?ids=ID&paper=bill'], 403);

        return [
            'manager' => [Role::Manager, array_fill_keys(array_keys($none), 200)],
            'order staff' => [Role::OrderStaff, array_fill_keys(array_keys($none), 200)],
            'packer' => [Role::Packer, ['orders' => 200, 'orders/ID' => 200, 'orders/print?ids=ID' => 200] + $none],
            'accounts' => [Role::Accounts, $none],
        ];
    }

    /** @param array<string, int> $pages */
    #[DataProvider('roles')]
    public function test_each_role_opens_only_its_own_pages(Role $role, array $pages): void
    {
        $order = $this->order(to: OrderState::Confirmed);
        $this->as($role);
        foreach ($pages as $page => $status) {
            $this->assertSame($status, $this->get(self::AT.'/'.str_replace('ID', (string) $order->id, $page))->getStatusCode(), $page);
        }
    }

    public function test_a_packer_sees_what_to_pack_and_nothing_about_money_or_history(): void
    {
        $new = $this->order('+8801711111111');
        $order = $this->order(to: OrderState::Confirmed);
        $this->order(to: OrderState::Returned);
        $this->as(Role::Packer);

        $this->get(self::AT."/orders/$new->id")->assertNotFound();
        $this->get(self::AT."/orders/print?ids=$new->id")->assertNotFound();
        $this->move($new, 'confirmed')->assertNotFound();

        $props = $this->shown("/orders/$order->id");
        $this->assertSame(['confirmed', 'packed'], array_keys($props['counts']));
        $this->assertNull($props['unfinished']);
        $this->assertSame([$order->id], array_column($props['rows'], 'id'));
        foreach (['total', 'paid', 'subtotal', 'payments', 'events', 'history', 'customer_id', 'twins', 'track', 'ask', 'source'] as $secret) {
            $this->assertArrayNotHasKey($secret, $props['order'], $secret);
        }
        $this->assertArrayNotHasKey('price', $props['order']['lines'][0]);
        $this->assertSame(['packed'], $props['order']['steps']);

        // Searching does not go around it.
        $this->assertSame([$order->id], array_column($this->shown('/orders?q=01')['rows'], 'id'));
        $this->assertSame([], $this->shown('/orders?tab=new')['order'] ?? []);
        $this->assertSame('confirmed', $this->shown('/orders?tab=new')['tab']);
        $this->assertArrayNotHasKey('call', $this->shown('')['work']);
    }

    public function test_a_packer_packs_and_unpacks_and_does_no_other_step(): void
    {
        $order = $this->order(to: OrderState::Confirmed);
        $this->as(Role::Packer);

        $this->move($order, 'cancelled')->assertForbidden();
        $this->move($order, 'packed')->assertRedirect()->assertSessionHasNoErrors();
        $order = $this->now($order);
        $this->move($order, 'sent')->assertForbidden();
        $this->move($order, 'cancelled')->assertForbidden();
        // A version that is not there yet does not get past the question of who may do it.
        $this->move($order, 'sent', $order->version + 1)->assertSessionHasErrors('seen');
        $this->move($order, 'confirmed')->assertSessionHasNoErrors();
        $this->assertSame('confirmed', $this->now($order)->state->value);
        foreach (['pay', 'happened', 'change'] as $path) {
            $this->post(self::AT."/orders/$order->id/$path", [])->assertForbidden();
        }
    }

    public function test_only_owner_and_manager_put_a_finished_order_right(): void
    {
        $order = $this->order(to: OrderState::Delivered);
        $this->as(Role::OrderStaff);
        $this->assertSame(['returned'], $this->shown("/orders/$order->id")['order']['steps']);
        $this->move($order, 'sent')->assertForbidden();

        $this->as(Role::Manager);
        $this->move($order, 'sent')->assertSessionHasNoErrors();
        $this->assertSame('sent', $this->now($order)->state->value);
    }

    public function test_orders_of_another_shop_are_out_of_reach(): void
    {
        $other = $this->shop($this->person('+8801712000002', 'Rahim'), 'other-shop');
        [$theirs, $left, $customer, $sari] = $this->inShop(function (): array {
            ShopFront::mine()->update(['delivery_dhaka' => 7000]);
            $sari = $this->thing('Their thing');
            $order = app(WriteOrder::class)->take(new StaffOrder(new Buyer('Secret Buyer', '+8801555555555', 'Hidden road 5', 'dhaka'), Basket::of([$sari->id => 1]), null, 0, 107000), 'hand', (string) Str::uuid());
            $left = UnfinishedOrder::query()->create(['once_key' => (string) Str::uuid(), 'phone' => '+8801666666666', 'basket' => [$sari->id => 1]]);

            return [$order, $left, $order->customer_id, $sari];
        }, $other);
        $mine = $this->order();

        foreach (["/orders/$theirs->id", "/orders/$theirs->id/change", "/orders/print?ids=$theirs->id", "/customers/$customer"] as $path) {
            $this->get(self::AT.$path)->assertNotFound();
        }
        $this->move($theirs, 'confirmed')->assertNotFound();
        $this->post(self::AT."/orders/$theirs->id/change", $this->form(['seen' => $theirs->version]))->assertNotFound();
        $this->post(self::AT."/orders/$theirs->id/pay", ['amount' => '10', 'how' => 'cash', 'key' => (string) Str::uuid()])->assertNotFound();
        $this->post(self::AT."/orders/$theirs->id/happened", ['what' => 'no_answer'])->assertNotFound();
        $this->post(self::AT."/customers/$customer/note", ['text' => 'x'])->assertNotFound();
        $this->delete(self::AT."/orders/unfinished/$left->id")->assertRedirect();
        $this->assertSame(1, $this->inShop(fn () => UnfinishedOrder::query()->count(), $other));

        // Mixed into my own work.
        $this->get(self::AT."/orders/print?ids=$mine->id,$theirs->id")->assertOk()->assertSee('Labonee')->assertDontSee('Secret Buyer');
        $this->post(self::AT.'/orders', $this->form(['lines' => [['id' => $sari->id, 'pieces' => 1]], 'total' => 107000]))->assertSessionHasErrors('order');
        $this->assertSame('', $this->shown("/orders/new?from=$left->id")['values']['phone']);
        $this->assertSame('', $this->shown("/orders/new?customer=$customer")['values']['phone']);
        $this->getJson(self::AT."/orders/goods?ids[]=$sari->id")->assertExactJson([]);
        $this->getJson(self::AT.'/orders/goods?q=Their')->assertExactJson([]);
        $this->postJson(self::AT.'/orders/buyer', ['phone' => '01555555555'])->assertJson(['name' => null, 'address' => null]);
        $this->postJson(self::AT.'/orders/message', ['body' => 'Their thing 01712345678'])->assertJson(['lines' => [], 'maybe' => []]);
        $this->assertSame([], $this->shown('/orders?q=Secret')['rows']);
        $this->assertSame([], $this->shown('/customers?q=01555555555')['rows']);

        // Nor through the address of the other shop.
        $this->get('/s/other-shop/orders')->assertNotFound();
        $this->get("/s/other-shop/orders/$theirs->id")->assertNotFound();
    }

    // The list

    public function test_the_list_has_tabs_counts_and_a_search(): void
    {
        $first = $this->order();
        $this->order('+8801711111111', OrderState::Confirmed, 'Rina 100% Begum');
        $this->order('+8801722222222', OrderState::Cancelled, 'Karim');

        $props = $this->shown('/orders');
        $this->assertSame(['new', 1, 1, 1], [$props['tab'], $props['counts']['new'], $props['counts']['confirmed'], $props['counts']['cancelled']]);
        $this->assertSame([$first->id], array_column($props['rows'], 'id'));
        $this->assertSame(['Karim'], array_column($this->shown('/orders?tab=cancelled')['rows'], 'name'));

        $finds = fn (string $words) => array_column($this->shown('/orders?q='.urlencode($words))['rows'], 'number');
        $this->assertSame([1001], $finds('1001'));
        $this->assertSame([1001], $finds('১০০১'));
        $this->assertSame([1002], $finds('01711-111111'));
        $this->assertSame([1002], $finds('+880 1711 111111'));
        $this->assertSame([1003], $finds('2222'));
        $this->assertSame([1002], $finds('100%'));
        $this->assertSame([1003], $finds('karim'));
        $this->assertSame([], $finds('_____'));
        $this->assertSame([], $finds("' or 1=1"));
    }

    public function test_the_list_comes_in_pages_and_asks_the_database_the_same_for_many_orders(): void
    {
        $asked = function (): int {
            $count = 0;
            app('db')->listen(function () use (&$count): void {
                $count++;
            });
            $this->get(self::AT.'/orders')->assertOk();

            return $count;
        };
        $this->order();
        $this->order('+8801711111111');
        $few = $asked();
        foreach (range(1, 31) as $i) {
            $this->order('+88017'.str_pad((string) $i, 8, '3', STR_PAD_LEFT));
        }
        app('db')->connection()->getEventDispatcher()?->forget('Illuminate\Database\Events\QueryExecuted');
        $this->assertSame($few, $asked());

        $props = $this->shown('/orders');
        $this->assertCount(30, $props['rows']);
        $this->assertStringContainsString('page=2', $props['after']);
        $this->assertCount(3, $this->shown('/orders?page=2')['rows']);
        $this->shown('/orders?page=999999999999999999999&tab[]=x&q[]=y');
    }

    // Moving and paying

    public function test_moving_an_order_keeps_the_place_in_the_list_and_nothing_foreign(): void
    {
        $order = $this->order();
        $this->post(self::AT."/orders/$order->id/move", ['to' => 'confirmed', 'seen' => $order->version, 'keep' => 'tab=new&q=lab&page=2&evil=http://bad.test&shop=other-shop'])
            ->assertRedirect(url(self::AT."/orders/$order->id?tab=new&q=lab&page=2"));
        $this->assertSame('confirmed', $this->now($order)->state->value);
    }

    public function test_an_old_page_and_a_missing_piece_are_explained(): void
    {
        $order = $this->order();
        $this->move($order, 'confirmed')->assertSessionHasNoErrors();
        $this->move($order, 'cancelled')->assertSessionHasErrors(['seen' => __('orders.refused.old_page', [], 'bn')]);
        $this->move($this->now($order), 'delivered')->assertSessionHasErrors('seen');
        $this->move($this->now($order), 'nonsense')->assertSessionHasErrors('to');

        $rare = $this->inShop(fn () => $this->thing('Rare thing', pieces: 0));
        $second = $this->order('+8801711111111', variant: $rare);
        $this->move($second, 'confirmed')->assertSessionHasErrors('order');
        $this->assertStringContainsString('Rare thing', session('errors')->first('order'));
        $this->assertSame('new', $this->now($second)->state->value);
    }

    public function test_money_that_came_is_written_down_once(): void
    {
        $order = $this->order();
        $pay = fn (array $change) => $this->post(self::AT."/orders/$order->id/pay", ['amount' => '৫০০', 'how' => 'bkash', 'reference' => 'TRX9', 'key' => 'b7f0e8f6-54fd-4a6a-8f6c-2a3a2b9f0a11', ...$change]);

        $pay([])->assertSessionHasNoErrors();
        $pay([])->assertSessionHasNoErrors();
        $this->assertSame(50000, $this->now($order)->paid);
        foreach ([['amount' => '0'], ['amount' => '-5'], ['amount' => 'abc'], ['amount' => '99999'], ['how' => 'gold'], ['key' => 'x']] as $wrong) {
            $pay([...$wrong, 'key' => $wrong['key'] ?? (string) Str::uuid()])->assertSessionHasErrors();
        }
        $pay(['amount' => '600', 'back' => true, 'key' => (string) Str::uuid()])->assertSessionHasErrors('amount');
        $pay(['amount' => '200', 'back' => true, 'key' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame(30000, $this->now($order)->paid);
        $this->assertSame([50000, -20000], $this->inShop(fn () => OrderPayment::query()->orderBy('id')->pluck('amount')->all()));
        $this->assertSame(77000, $this->shown("/orders/$order->id")['order']['collect']);
    }

    public function test_the_advance_is_asked_when_the_rule_says_so(): void
    {
        $order = $this->order();
        $this->post(self::AT."/orders/$order->id/happened", ['what' => 'asked'])->assertRedirect();
        $this->assertSame(['written'], $this->inShop(fn () => OrderEvent::query()->where('order_id', $order->id)->pluck('kind')->all()));

        foreach (range(1, 3) as $ignored) {
            $this->order(to: OrderState::Returned);
        }
        $this->inShop(fn () => ShopFront::mine()->update(['advance_on' => true, 'advance_under' => 60, 'advance_after' => 3]));
        $seen = $this->shown("/orders/$order->id")['order'];
        $this->assertSame([7000, 3, true], [$seen['ask'], $seen['history']['returned'], $seen['history']['weak']]);
        $this->assertStringContainsString('70', $seen['ask_text']);

        $this->post(self::AT."/orders/$order->id/happened", ['what' => 'asked']);
        $this->post(self::AT."/orders/$order->id/happened", ['what' => 'no_answer']);
        $this->post(self::AT."/orders/$order->id/happened", ['what' => 'delivered'])->assertSessionHasErrors('what');
        $this->assertSame(7000, $this->now($order)->asked_advance);
        $this->move($this->now($order), 'confirmed')->assertSessionHasErrors('order');
        $this->move($this->now($order), 'confirmed', without: true)->assertSessionHasNoErrors();
    }

    // Writing and changing

    public function test_an_order_is_written_by_hand(): void
    {
        $this->inShop(function (): void {
            UnfinishedOrder::query()->create(['once_key' => (string) Str::uuid(), 'phone' => self::PHONE, 'basket' => [$this->sari->id => 1]]);
            UnfinishedOrder::query()->create(['once_key' => (string) Str::uuid(), 'phone' => '+8801777777777', 'basket' => [$this->sari->id => 1]]);
        });
        $form = $this->form(['delivery' => '১০০', 'lowered' => '50', 'total' => 205000, 'phone' => '০১৮১৯৩৩৬২০০']);
        $this->post(self::AT.'/orders', $form)->assertSessionHasNoErrors();
        $this->post(self::AT.'/orders', $form)->assertSessionHasNoErrors();

        $order = $this->inShop(fn () => Order::query()->sole());
        $this->assertSame([200000, 5000, 10000, 205000, 'hand', self::PHONE], [$order->subtotal, $order->lowered, $order->delivery, $order->total, $order->source, $order->phone]);
        $this->assertSame(['+8801777777777'], $this->inShop(fn () => UnfinishedOrder::query()->pluck('phone')->all()));
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function wrongForms(): array
    {
        return [
            'no name' => [['name' => ''], 'name'], 'short phone' => [['phone' => '0181933'], 'phone'], 'no address' => [['address' => 'x'], 'address'],
            'no area' => [['area' => 'moon'], 'area'], 'no goods' => [['lines' => []], 'lines'], 'goods as text' => [['lines' => 'x'], 'lines'],
            'no pieces' => [['lines' => [['id' => 1, 'pieces' => 0]]], 'lines.0.pieces'], 'too many pieces' => [['lines' => [['id' => 1, 'pieces' => 1000000]]], 'lines.0.pieces'],
            'twice the same' => [['lines' => [['id' => 1, 'pieces' => 1], ['id' => 1, 'pieces' => 1]]], 'lines.0.id'],
            'odd delivery' => [['delivery' => 'ten'], 'delivery'], 'huge delivery' => [['delivery' => '10001'], 'delivery'], 'minus' => [['lowered' => '-5'], 'lowered'],
            'lowered too far' => [['lowered' => '5000'], 'lowered'], 'other total' => [['total' => 1], 'total'], 'no key' => [['key' => 'abc'], 'key'], 'odd source' => [['source' => 'shop'], 'source'],
        ];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('wrongForms')]
    public function test_a_wrong_form_names_the_field_and_saves_nothing(array $change, string $field): void
    {
        $this->post(self::AT.'/orders', $this->form($change))->assertSessionHasErrors($field);
        $this->assertSame([0, 0], $this->inShop(fn () => [Order::query()->count(), Customer::query()->count()]));
    }

    public function test_every_wrong_field_is_named_at_once(): void
    {
        $this->owner->update(['locale' => 'en']);
        $this->post(self::AT.'/orders', $this->form(['name' => '', 'phone' => '0181933', 'area' => '', 'delivery' => 'ten', 'lines' => []]))
            ->assertSessionHasErrors(['name', 'phone', 'area' => 'Choose where it goes.', 'delivery', 'lines' => 'Add at least one product.']);
        $this->post(self::AT.'/orders', $this->form(['address' => '']))->assertSessionHasErrors(['address' => 'Fill in the address.']);
    }

    public function test_an_order_is_changed_with_the_price_that_was_agreed(): void
    {
        $sent = $this->order('+8801711111111', OrderState::Sent);
        $order = $this->order(to: OrderState::Confirmed);
        $this->inShop(fn () => $this->sari->update(['price' => 150000]));
        $page = $this->shown("/orders/$order->id/change");
        // Its own kept piece counts as free for it.
        $this->assertSame([100000, true, 4], [$page['lines'][0]['price'], $page['lines'][0]['agreed'], $page['lines'][0]['free']]);

        $this->post(self::AT."/orders/$order->id/change", $this->form(['seen' => $order->version]))->assertSessionHasNoErrors();
        $this->assertSame([200000, 207000], [$this->now($order)->subtotal, $this->now($order)->total]);
        $this->post(self::AT."/orders/$order->id/change", $this->form(['seen' => $order->version]))->assertSessionHasErrors('seen');

        $this->get(self::AT."/orders/$sent->id/change")->assertRedirect(url(self::AT."/orders/$sent->id"));
        $this->post(self::AT."/orders/$sent->id/change", $this->form(['seen' => $sent->version]))->assertSessionHasErrors('seen');
    }

    public function test_a_left_checkout_becomes_an_order(): void
    {
        $left = $this->inShop(function (): UnfinishedOrder {
            $gone = $this->thing('Gone thing');
            $gone->product->update(['status' => 'draft']);

            return UnfinishedOrder::query()->create(['once_key' => (string) Str::uuid(), 'phone' => self::PHONE, 'name' => 'Rina', 'address' => 'Kushtia town', 'basket' => [$this->sari->id => 2, $gone->id => 1]]);
        });
        $row = $this->shown('/orders/unfinished')['rows'][0];
        $this->assertSame(['Rina', '01819336200', ['Tangail saree', 'Gone thing']], [$row['name'], $row['phone'], $row['goods']]);

        $page = $this->shown("/orders/new?from=$left->id");
        $this->assertSame(['Rina', '01819336200', 'outside', $left->once_key], [$page['values']['name'], $page['values']['phone'], $page['values']['area'], $page['values']['key']]);
        $this->assertSame([[$this->sari->id, 2]], array_map(fn (array $line) => [$line['id'], $line['pieces']], $page['lines']));

        $this->post(self::AT.'/orders', $this->form(['key' => $left->once_key]))->assertSessionHasNoErrors();
        $this->assertSame([], $this->shown('/orders/unfinished')['rows']);
    }

    public function test_goods_are_found_by_name_colour_and_code(): void
    {
        $this->inShop(function (): void {
            $blue = $this->thing('Panjabi', option: 'Blue');
            $blue->update(['sku' => 'PJ-7', 'offer_price' => 80000]);
            $this->thing('Old thing')->product->update(['status' => 'draft']);
        });
        foreach (['panjabi blue', 'BLUE', 'pj-7'] as $words) {
            $this->getJson(self::AT.'/orders/goods?q='.urlencode($words))->assertJsonCount(1)->assertJsonPath('0.price', 80000)->assertJsonPath('0.free', 5);
        }
        $this->getJson(self::AT.'/orders/goods?q=Old')->assertExactJson([]);
        $this->getJson(self::AT.'/orders/goods?q=%25')->assertExactJson([]);
        $this->getJson(self::AT.'/orders/goods?ids[]=99999999999999999999')->assertStatus(422);
        $this->getJson(self::AT.'/orders/goods?q[]=x')->assertStatus(422);
    }

    // Messages

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function messages(): array
    {
        $a = ['name' => 'রুমানা আক্তার', 'phone' => '01712345678'];

        return [
            'with labels' => ["নাম: রুমানা আক্তার\nঠিকানা: বাসা 12, রোড 4, মিরপুর 10, ঢাকা\nমোবাইল: 01712345678\nটাঙ্গাইল শাড়ি 2টা", [...$a, 'address' => 'বাসা 12, রোড 4, মিরপুর 10, ঢাকা', 'area' => 'dhaka', 'pieces' => 2]],
            'without labels' => ["রুমানা আক্তার\n০১৭১২-৩৪৫৬৭৮\nগ্রাম বালিয়াপাড়া, থানা সদর, কুষ্টিয়া\nটাঙ্গাইল শাড়িটা দুইটা নিব", [...$a, 'area' => 'outside', 'pieces' => 2]],
            'letters of one sign' => ["রুমানা আক্তার\n01712345678\nকলেজ মোড়, জ\u{09DF}পুরহাট", [...$a, 'area' => 'outside']],
            'letters of two signs' => ["রুমানা আক্তার\n01712345678\nকলেজ রোড, জ\u{09AF}\u{09BC}পুরহাট", [...$a, 'area' => 'outside']],
            'english' => ["Name: Rumana Akter\nPhone +880 1712-345678\nAddress: House 5, Road 2, Uttara, Dhaka\nI want the tangail saree, 3 pcs", ['name' => 'Rumana Akter', 'phone' => '01712345678', 'area' => 'dhaka', 'pieces' => 3]],
            'only a question' => ['দাম কত?', ['name' => null, 'phone' => '', 'address' => null, 'area' => null]],
            'a number that is no phone' => ['TrxID 98017123456789 টাকা 1500', ['phone' => '']],
        ];
    }

    /** @param array<string, mixed> $wanted */
    #[DataProvider('messages')]
    public function test_a_message_is_read(string $body, array $wanted): void
    {
        $saree = $this->inShop(function () use ($body): Variant {
            $this->thing('জামদানি ওড়না');

            return str_contains($body, 'saree') ? $this->sari : $this->thing('টাঙ্গাইল শাড়ি');
        });
        $answer = $this->postJson(self::AT.'/orders/message', ['body' => $body])->assertOk();
        foreach (array_diff_key($wanted, ['pieces' => 0]) as $field => $value) {
            $this->assertSame($value, $answer->json($field), $field);
        }
        if (isset($wanted['pieces'])) {
            $this->assertSame([[$saree->id, $wanted['pieces']]], array_map(fn (array $line) => [$line['id'], $line['pieces']], $answer->json('lines')));
        }
    }

    public function test_two_products_that_fit_are_offered_and_none_is_chosen(): void
    {
        $ids = $this->inShop(fn () => [$this->thing('Cotton saree red')->id, $this->thing('Cotton saree green')->id]);
        $answer = $this->postJson(self::AT.'/orders/message', ['body' => 'cotton saree chai']);
        $this->assertSame([], $answer->json('lines'));
        $this->assertEqualsCanonicalizing($ids, array_column($answer->json('maybe'), 'id'));

        $this->postJson(self::AT.'/orders/message', ['body' => 'cotton saree red'])->assertJsonPath('lines.0.id', $ids[0]);
    }

    public function test_a_very_odd_message_takes_no_time(): void
    {
        $started = microtime(true);
        foreach (['address '.str_repeat('house ', 300), str_repeat('0 1 ', 500), str_repeat('নাম', 600), str_repeat("\u{09BC}", 2000), str_repeat('01712345678', 180), str_repeat(', ,', 660)] as $body) {
            $this->postJson(self::AT.'/orders/message', ['body' => $body])->assertOk();
        }
        $this->postJson(self::AT.'/orders/message', ['body' => str_repeat('x', 2001)])->assertStatus(422);
        $this->assertLessThan(4, microtime(true) - $started);
    }

    // Buyers

    public function test_the_page_of_a_buyer(): void
    {
        $this->order(to: OrderState::Delivered);
        $this->order(to: OrderState::Returned);
        $last = $this->order();
        $row = $this->shown('/customers?q=labonee')['rows'][0];
        $this->assertSame([3, 1, 2], [$row['orders'], $row['took'], $row['parcels']]);

        $page = $this->shown("/customers/$row[id]");
        $this->assertSame([107000, 1, 2, 'House 14, Dhanmondi'], [$page['customer']['bought'], $page['customer']['took'], $page['customer']['parcels'], $page['customer']['address']]);
        $this->assertSame($last->id, $page['orders'][0]['id']);

        $this->post(self::AT."/customers/$row[id]/note", ['text' => ' Calls after 8 PM '])->assertSessionHasNoErrors();
        $this->post(self::AT."/customers/$row[id]/note", ['text' => ''])->assertSessionHasErrors('text');
        $this->assertSame([['Calls after 8 PM', 'Sabrina']], $this->inShop(fn () => CustomerNote::query()->get()->map(fn (CustomerNote $note) => [$note->text, $note->by_name])->all()));
    }

    public function test_what_is_known_about_a_number_needs_the_right_to_see_buyers(): void
    {
        $this->order(to: OrderState::Returned);
        $this->postJson(self::AT.'/orders/buyer', ['phone' => '01819 336200'])->assertJson(['name' => 'Labonee Akter', 'history' => ['took' => 0, 'returned' => 1]]);
        $this->postJson(self::AT.'/orders/buyer', ['phone' => '0181933'])->assertOk();
        $this->as(Role::Packer);
        $this->postJson(self::AT.'/orders/buyer', ['phone' => '01819336200'])->assertForbidden();
    }

    // Paper

    public function test_labels_and_bills(): void
    {
        $this->inShop(function (): void {
            Coupon::query()->create(['code' => 'EID', 'kind' => 'taka', 'value' => 1000]);
            ShopFront::mine()->update(['bill_foot' => 'Thanks <b>again</b>', 'phone' => '+8801999999999', 'show_phone' => true, 'address' => 'Shop road 1', 'show_address' => false]);
        });
        $one = $this->order(name: '<script>alert(1)</script>');
        $two = $this->order('+8801711111111');
        $this->post(self::AT."/orders/$one->id/pay", ['amount' => '70', 'how' => 'cash', 'key' => (string) Str::uuid()]);

        $label = $this->get(self::AT."/orders/print?ids=$one->id,$two->id,$one->id,abc,-1,99999999999999999999")->assertOk();
        $label->assertSee('01819336200')->assertSee('1,000')->assertSee('01999999999')->assertDontSee('Shop road 1')
            ->assertSee('&lt;script&gt;alert(1)', false)->assertDontSee('<script>alert(1)', false);
        $this->assertSame(2, substr_count((string) $label->getContent(), 'class="barcode"'));

        foreach (['bill', 'a4'] as $paper) {
            $this->get(self::AT."/orders/print?ids=$one->id&paper=$paper")->assertOk()->assertSee('1,070')->assertSee('Thanks &lt;b&gt;again', false)->assertSee('Tangail saree');
        }
        foreach (['ids=', 'ids[]=1', 'ids=0', "ids=$one->id&paper=wall"] as $wrong) {
            $this->get(self::AT."/orders/print?$wrong")->assertNotFound();
        }
    }

    public function test_the_buyer_follows_the_steps(): void
    {
        $order = $this->order(to: OrderState::Packed);
        $this->post(self::AT."/orders/$order->id/pay", ['amount' => '70', 'how' => 'bkash', 'reference' => 'TRXSECRET', 'key' => (string) Str::uuid()]);
        $this->get("http://rongdhonu.poshora.test/o/$order->token")->assertOk()->assertSee('1,000')->assertSee(__('shopfront.track.titles.packed', [], 'bn'))
            ->assertDontSee('TRXSECRET')->assertDontSee('Sabrina')->assertDontSee('336200')->assertDontSee('Dhanmondi');
    }

    public function test_the_first_page_says_what_waits(): void
    {
        $this->assertFalse($this->shown('')['work']['any']);
        $this->order();
        $this->order('+8801711111111', OrderState::Confirmed);
        $this->order('+8801722222222', OrderState::Packed);
        $work = $this->shown('')['work'];
        $this->assertSame([true, 1, 1, 1, 0], [$work['any'], $work['call'], $work['pack'], $work['packed'], $work['unfinished']]);
        $this->assertNotNull($work['call_since']);

        $this->as(Role::Accounts);
        $this->assertNull($this->shown('')['work']);
    }
}
