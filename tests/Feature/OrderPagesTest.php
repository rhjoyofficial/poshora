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
        // The same answer for an order that is elsewhere and for one that never was.
        $this->move($new, 'confirmed')->assertRedirect(url(self::AT.'/orders'))->assertSessionHas('note', __('orders.not_to_pack', [], 'bn'));
        $this->post(self::AT.'/orders/999999/move', ['to' => 'packed', 'seen' => 1])->assertRedirect(url(self::AT.'/orders'))->assertSessionHas('note', __('orders.not_to_pack', [], 'bn'));
        $this->assertSame('new', $this->now($new)->state->value);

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

    public function test_another_order_from_the_same_page_is_never_lost(): void
    {
        $this->owner->update(['locale' => 'en']);
        $first = $this->form(['note' => 'Ring twice']);
        $this->post(self::AT.'/orders', $first)->assertSessionHasNoErrors();
        $number = $this->inShop(fn () => Order::query()->sole()->number);

        $others = [
            ['name' => 'Rina', 'phone' => '01711111111'], ['address' => 'Another road 5'], ['note' => ''], ['area' => 'outside', 'total' => 213000],
            ['lines' => [['id' => $this->sari->id, 'pieces' => 1]], 'total' => 107000], ['delivery' => '80', 'total' => 208000], ['lowered' => '10', 'delivery' => '80', 'total' => 207000],
        ];
        foreach ($others as $other) {
            $this->post(self::AT.'/orders', [...$first, ...$other])->assertSessionHasErrors(['key' => "Order $number was already saved from this page, so nothing was saved now. If this is one more order, save again."]);
        }
        $this->post(self::AT.'/orders', $first)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(1, $this->inShop(fn () => Order::query()->count()));

        // The page makes a new key and the same press saves it.
        $this->post(self::AT.'/orders', [...$first, ...$others[0], 'key' => (string) Str::uuid()])->assertSessionHasNoErrors();
        $this->assertSame(['Labonee Akter', 'Rina'], $this->inShop(fn () => Order::query()->orderBy('id')->pluck('name')->all()));
        $this->assertSame(['', ''], [$this->shown('/orders/new')['values']['key'], $this->shown('/orders/message')['values']['key']]);
    }

    public function test_the_link_for_the_buyer_opens(): void
    {
        $order = $this->order();
        $link = $this->shown("/orders/$order->id")['order']['track'];
        $this->assertSame("http://rongdhonu.poshora.test/o/$order->token", $link);
        $this->get($link)->assertOk();
    }

    public function test_what_an_order_keeps_is_free_for_itself(): void
    {
        $this->owner->update(['locale' => 'en']);
        $this->order('+8801711111111', OrderState::Confirmed);
        $order = $this->order(to: OrderState::Confirmed);
        $this->post(self::AT."/orders/$order->id/change", $this->form(['seen' => $order->version, 'lines' => [['id' => $this->sari->id, 'pieces' => 5]], 'total' => 507000]))
            ->assertSessionHasErrors(['order' => 'Only 4 of Tangail saree left. Lower the number, or correct the stock.']);
        $this->post(self::AT."/orders/$order->id/change", $this->form(['seen' => $order->version, 'lines' => [['id' => $this->sari->id, 'pieces' => 4]], 'total' => 407000]))->assertSessionHasNoErrors();
    }

    public function test_no_computer_word_stands_in_a_bangla_answer(): void
    {
        $order = $this->order();
        $left = ['pieces' => [], 'id' => []];
        foreach (['orders', "orders/$order->id/change", "orders/$order->id/move", "orders/$order->id/pay", "orders/$order->id/happened", 'orders/message', "customers/$order->customer_id/note"] as $path) {
            foreach ([[], ['lines' => [$left], 'name' => 'x', 'phone' => '1', 'area' => [], 'note' => [], 'key' => 'x', 'delivery' => [], 'lowered' => 'x', 'seen' => 'x', 'to' => 'x', 'amount' => [], 'how' => 'x', 'reference' => [], 'text' => str_repeat('x', 301), 'body' => []]] as $form) {
                $errors = $this->postJson(self::AT."/$path", $form)->assertStatus(422)->json('errors');
                foreach ($errors as $field => $said) {
                    $this->assertDoesNotMatchRegularExpression('/[a-z_]{2,}/', implode(' ', $said), "$path $field");
                }
            }
        }
    }

    // Messages

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function messages(): array
    {
        $a = ['name' => 'রুমানা আক্তার', 'phone' => '01712345678'];

        return [
            'with labels' => ["নাম: রুমানা আক্তার\nঠিকানা: বাসা 12, রোড 4, মিরপুর 10, ঢাকা\nমোবাইল: 01712345678\nটাঙ্গাইল শাড়ি 2টা", [...$a, 'address' => 'বাসা 12, রোড 4, মিরপুর 10, ঢাকা', 'area' => 'dhaka', 'pieces' => 2]],
            'without labels' => ["রুমানা আক্তার\n০১৭১২-৩৪৫৬৭৮\nগ্রাম বালিয়াপাড়া, থানা সদর, কুষ্টিয়া\nটাঙ্গাইল শাড়িটা দুইটা নিব", [...$a, 'area' => 'outside', 'pieces' => 2]],
            'letters of one sign' => ["রুমানা আক্তার\n01712345678\nকলেজ মোড়, জ\u{09DF}পুরহাট", [...$a, 'area' => 'outside']],
            'letters of two signs' => ["রুমানা আক্তার\n01712345678\nকলেজ রোড, জ\u{09AF}\u{09BC}পুরহাট", [...$a, 'area' => 'outside']],
            'english' => ["Name: Rumana Akter\nPhone +880 1712-345678\nAddress: House 5, Road 2, Uttara, Dhaka\nI want the tangail saree, 3 pcs", ['name' => 'Rumana Akter', 'phone' => '01712345678', 'area' => 'dhaka', 'pieces' => 3]],
            'only a question' => ['দাম কত?', ['name' => null, 'phone' => '', 'address' => null, 'area' => null]],
            'all in one line' => ['নাম: রুমানা আক্তার মোবাইল: 01712345678 ঠিকানা: বাসা 12, রোড 4, মিরপুর, ঢাকা পণ্য: টাঙ্গাইল শাড়ি 2টা', [...$a, 'address' => 'বাসা 12, রোড 4, মিরপুর, ঢাকা', 'area' => 'dhaka', 'pieces' => 2]],
            'one line in english' => ['Name: Rumana Akter Phone: 01712345678 Address: House 5, Road 2, Uttara, Dhaka Product: tangail saree x2', ['name' => 'Rumana Akter', 'address' => 'House 5, Road 2, Uttara, Dhaka', 'phone' => '01712345678', 'pieces' => 2]],
            'the word phone behind the name' => ["Rumana Akter Phone 01712345678\nHouse 5, Uttara, Dhaka", ['name' => 'Rumana Akter', 'phone' => '01712345678', 'area' => 'dhaka']],
            'an address of many lines' => ["নাম: রুমানা আক্তার\nঠিকানা: বাসা 12\nরোড 4, কলেজ পাড়া\nকুষ্টিয়া সদর, কুষ্টিয়া\n01712345678\nটাঙ্গাইল শাড়ি 1টা", [...$a, 'address' => 'বাসা 12, রোড 4, কলেজ পাড়া, কুষ্টিয়া সদর, কুষ্টিয়া', 'area' => 'outside', 'pieces' => 1]],
            'village, thana and district' => ["নামঃ রুমানা আক্তার\nগ্রামঃ বালিয়াপাড়া\nথানাঃ সদর\nজেলাঃ কুষ্টিয়া\nমোবাইলঃ ০১৭১২৩৪৫৬৭৮", [...$a, 'address' => 'গ্রাম বালিয়াপাড়া, থানা সদর, জেলা কুষ্টিয়া', 'area' => 'outside']],
            'visarga as a colon' => ["নামঃ রুমানা আক্তার\nঠিকানাঃ বাসা 12, মিরপুর, ঢাকা\nমোবাইলঃ 01712345678", [...$a, 'address' => 'বাসা 12, মিরপুর, ঢাকা', 'area' => 'dhaka']],
            'a label alone on its line' => ["নাম\nরুমানা আক্তার\nঠিকানা\nবাসা 12, মিরপুর, ঢাকা\nমোবাইল\n01712345678", [...$a, 'address' => 'বাসা 12, মিরপুর, ঢাকা']],
            'a greeting first' => ["আসসালামু আলাইকুম আপু\nরুমানা আক্তার\n01712345678\nবাসা 12, মিরপুর, ঢাকা", [...$a, 'address' => 'বাসা 12, মিরপুর, ঢাকা']],
            'a wish first' => ["ভাইয়া টাঙ্গাইল শাড়ি নিতে চাই\nআমার নাম রুমানা আক্তার, নাম্বার 01712345678\nবাসা 12, মিরপুর, ঢাকা", $a],
            'the name of the goods' => ["পণ্যের নাম: টাঙ্গাইল শাড়ি\nপরিমাণ: 3\nনাম: রুমানা আক্তার\nমোবাইল: 01712345678", [...$a, 'pieces' => 3]],
            'goods on the first line' => ["টাঙ্গাইল শাড়ি\nরুমানা আক্তার\n01712345678", [...$a, 'pieces' => 1]],
            'taka are no pieces' => ["রুমানা আক্তার\n01712345678\nটাঙ্গাইল শাড়ি, ৫০ টাকা বিকাশ করেছি", [...$a, 'pieces' => 1]],
            'an hour is no number of pieces' => ["রুমানা আক্তার\n01712345678\nটাঙ্গাইল শাড়ি। ৫টায় ফোন দিবেন", [...$a, 'pieces' => 1]],
            'after five' => ["রুমানা আক্তার\n01712345678\nটাঙ্গাইল শাড়ি 2টা, 5টার পর ফোন দিবেন", [...$a, 'pieces' => 2]],
            'a hundred' => ["রুমানা আক্তার\n01712345678\nটাঙ্গাইল শাড়ি ১০০ পিস", [...$a, 'pieces' => 100]],
            'times two' => ["Rumana Akter\n01712345678\ntangail saree x2", ['name' => 'Rumana Akter', 'pieces' => 2]],
            'a house with the name of a town' => ["রুমানা আক্তার\n01712345678\nরংপুর হাউজ, রোড 4, ধানমন্ডি, ঢাকা", [...$a, 'area' => 'dhaka']],
            'a suburb outside the city charge' => ["রুমানা আক্তার\n01712345678\nব্যাংক কলোনি, সাভার, ঢাকা", [...$a, 'area' => 'outside']],
            'a phone with 0088' => ["রুমানা আক্তার\n0088 01712345678", $a], 'a phone without zero' => ["রুমানা আক্তার\n1712345678", $a],
            'a phone with dots' => ["রুমানা আক্তার\n01712.345.678", $a], 'a phone with brackets' => ["রুমানা আক্তার\n(+88) 01712-345678", $a],
            'two phones' => ["রুমানা আক্তার\n01712345678 অথবা 01812345678", [...$a, 'other' => '01812345678']],
            'the same phone twice' => ["রুমানা আক্তার\n01712345678, +8801712345678", [...$a, 'other' => '']],
            'a sari named after a district' => ["রুমানা আক্তার\n01712345678\nকলেজ রোড, টাঙ্গাইল", [...$a, 'address' => 'কলেজ রোড, টাঙ্গাইল', 'area' => 'outside', 'lines' => []]],
            'the next sentence is not the name' => ['Hi, my name is Karim. I want the tangail saree. 01712345678. House 5, Uttara, Dhaka', ['name' => 'Karim', 'phone' => '01712345678', 'address' => 'House 5, Uttara, Dhaka', 'pieces' => 1]],
            'short lines of an address' => ['রুমানা আক্তার। ০১৭১২৩৪৫৬৭৮। বাসা ৫। রোড ৩। ধানমন্ডি। ঢাকা', [...$a, 'address' => 'বাসা 5, রোড 3, ধানমন্ডি, ঢাকা']],
            'bangla in english letters' => ["Nam: Rina Akter\nThikana: basa 5, road 3, Mirpur 10, Dhaka\nNumber: 01712345678\ntangail saree 2 ta", ['name' => 'Rina Akter', 'phone' => '01712345678', 'address' => 'basa 5, road 3, Mirpur 10, Dhaka', 'pieces' => 2]],
            'a long name' => ["মোছাঃ জান্নাতুল ফেরদৌস তাবাসসুম চৌধুরী (মিতু)\n০১৭১২৩৪৫৬৭৮", ['name' => 'মোছাঃ জান্নাতুল ফেরদৌস তাবাসসুম চৌধুরী (মিতু)']],
            'a payment number' => ["bKash TrxID 01712345679 AB\nRina\nphone 01712345678", ['name' => 'Rina', 'phone' => '01712345678', 'other' => '']],
            'the name হাইদার আলী' => ["হাইদার আলী\n01712345678\nবাসা 12, মিরপুর, ঢাকা\nসুন্দরবন কুরিয়ার", ['name' => 'হাইদার আলী', 'address' => 'বাসা 12, মিরপুর, ঢাকা']],
            'the name দিনা' => ["দিনা\n01712345678\nবাসা 12, মিরপুর, ঢাকা\nসুন্দরবন কুরিয়ার", ['name' => 'দিনা', 'address' => 'বাসা 12, মিরপুর, ঢাকা']],
            'the name দামিনী' => ["দামিনী\n01712345678\nবাসা 12, মিরপুর, ঢাকা\nসুন্দরবন কুরিয়ার", ['name' => 'দামিনী', 'address' => 'বাসা 12, মিরপুর, ঢাকা']],
            'the name নিবেদিতা' => ["নিবেদিতা\n01712345678\nবাসা 12, মিরপুর, ঢাকা\nসুন্দরবন কুরিয়ার", ['name' => 'নিবেদিতা', 'address' => 'বাসা 12, মিরপুর, ঢাকা']],
            'the name সদর উদ্দিন' => ["সদর উদ্দিন\n01712345678\nবাসা 12, মিরপুর, ঢাকা\nসুন্দরবন কুরিয়ার", ['name' => 'সদর উদ্দিন', 'address' => 'বাসা 12, মিরপুর, ঢাকা']],
            'the name কতুব' => ["কতুব\n01712345678\nবাসা 12, মিরপুর, ঢাকা\nসুন্দরবন কুরিয়ার", ['name' => 'কতুব', 'address' => 'বাসা 12, মিরপুর, ঢাকা']],
            'the name নগদ আলী' => ["নগদ আলী\n01712345678\nবাসা 12, মিরপুর, ঢাকা\nসুন্দরবন কুরিয়ার", ['name' => 'নগদ আলী', 'address' => 'বাসা 12, মিরপুর, ঢাকা']],
            'the name আবুল বাসার' => ["আবুল বাসার\n01712345678\nবাসা 12, মিরপুর, ঢাকা\nসুন্দরবন কুরিয়ার", ['name' => 'আবুল বাসার', 'address' => 'বাসা 12, মিরপুর, ঢাকা']],
            'the name মোড়ল সাহেব' => ["মোড়ল সাহেব\n01712345678\nবাসা 12, মিরপুর, ঢাকা\nসুন্দরবন কুরিয়ার", ['name' => 'মোড়ল সাহেব', 'address' => 'বাসা 12, মিরপুর, ঢাকা']],
            'the time, it is five' => ["রুমানা আক্তার\n01712345678\nটাঙ্গাইল শাড়ি। ৫টা বাজে ফোন দিবেন", [...$a, 'pieces' => 1]],
            'the time, in the morning at ten' => ["রুমানা আক্তার\n01712345678\nটাঙ্গাইল শাড়ি। সকাল দশটা বাজে", [...$a, 'pieces' => 1]],
            'the time, about seven' => ["রুমানা আক্তার\n01712345678\nটাঙ্গাইল শাড়ি। ৭টা নাগাদ", [...$a, 'pieces' => 1]],
            'the time, until nine' => ["রুমানা আক্তার\n01712345678\nটাঙ্গাইল শাড়ি। রাত ৯টা পর্যন্ত", [...$a, 'pieces' => 1]],
            'the time, from five to seven' => ["রুমানা আক্তার\n01712345678\nটাঙ্গাইল শাড়ি। ৫টা থেকে ৭টার মধ্যে", [...$a, 'pieces' => 1]],
            'the time, half past five' => ["রুমানা আক্তার\n01712345678\nটাঙ্গাইল শাড়ি। সাড়ে পাঁচটায়", [...$a, 'pieces' => 1]],
            'the time, in english letters' => ["রুমানা আক্তার\n01712345678\nটাঙ্গাইল শাড়ি। bikal 5ta te call diben", [...$a, 'pieces' => 1]],
            'the time, and two pieces in the morning' => ["রুমানা আক্তার\n01712345678\nটাঙ্গাইল শাড়ি। সকালে ২টা দিবেন", [...$a, 'pieces' => 2]],
            'the name Salam' => ["Abdus Salam\n01712345678\nHouse 9, Savar\nlal sari", ['name' => 'Abdus Salam', 'address' => 'House 9, Savar']],
            'the name Bari' => ["Abdul Bari\n01712345678\nHouse 9, Savar\nlal sari", ['name' => 'Abdul Bari', 'address' => 'House 9, Savar']],
            'no name above the address' => ["01712345678\nHouse 9, Savar\nlal sari", ['name' => null, 'address' => 'House 9, Savar']],
            'an address left open' => ["Name: Rina\nAddress:\nPhone: 01712345678\nটাঙ্গাইল শাড়ি 2 pcs", ['name' => 'Rina', 'address' => null, 'pieces' => 2]],
            'an address left open above the goods' => ["Name: Rina\nAddress:\nটাঙ্গাইল শাড়ি 2 pcs", ['name' => 'Rina', 'address' => null, 'pieces' => 2]],
            'a name left open' => ["Name:\nPhone: 01712345678\nHouse 5, Banani, Dhaka", ['name' => null, 'address' => 'House 5, Banani, Dhaka']],
            'a name left open above the address' => ["Name:\nHouse 5, Banani, Dhaka\n01712345678", ['name' => null, 'address' => 'House 5, Banani, Dhaka']],
            'thick letters of a chat' => ["*নাম:* রুমানা আক্তার\n*ঠিকানা:* বাসা 12, মিরপুর, ঢাকা\n01712345678", [...$a, 'address' => 'বাসা 12, মিরপুর, ঢাকা']],
            'all in one breath' => ['আমার নাম রুমানা আক্তার আমার বাসা বনানী ঢাকা 01712345678', [...$a, 'area' => 'dhaka']],
            'a number that is no phone' => ['TrxID 98017123456789 টাকা 1500', ['phone' => '']],
        ];
    }

    /** @param array<string, mixed> $wanted */
    #[DataProvider('messages')]
    public function test_a_message_is_read(string $body, array $wanted): void
    {
        $saree = $this->inShop(function () use ($body): Variant {
            $this->thing('জামদানি ওড়না');

            return str_contains($body, 'saree') ? $this->sari : $this->thing('টাঙ্গাইল শাড়ি');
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

    public function test_a_number_beside_the_goods_is_read_for_what_it_is(): void
    {
        $this->inShop(fn () => [$this->thing('সুতি পাঞ্জাবি'), $this->thing('কাপ সেট ৬ পিস'), $this->thing('রেশমি চুড়ি ১ ডজন'), $this->thing('Deshi egg 12 pcs')]);
        foreach ([
            'সুতি পাঞ্জাবি ৪২ - ২টা' => 2, 'সুতি পাঞ্জাবি ৯টা - ৫টা' => 1, 'সুতি পাঞ্জাবি ৮টা ৩০ মিনিটে' => 1, 'সুতি পাঞ্জাবি বেলা ৩টা' => 1,
            'সুতি পাঞ্জাবি *2 (100*2)' => 2, 'সুতি পাঞ্জাবি *2*' => 2, '*সুতি পাঞ্জাবি* 2টা' => 2, 'সুতি পাঞ্জাবি 2 x 850' => 2, 'সুতি পাঞ্জাবি 850 x 2' => 2, 'সুতি পাঞ্জাবি 90 x 100' => 1,
            'সুতি পাঞ্জাবি ৪২ x ২' => 2, 'সুতি পাঞ্জাবি সাইজ 42 *2 pcs' => 2, 'সুতি পাঞ্জাবি 38 x 3 = 2550' => 3, 'সুতি পাঞ্জাবি সাইজ *42*' => 1, 'সুতি পাঞ্জাবি *650*' => 1, 'সুতি পাঞ্জাবি ২টা ৫ মিনিট পরে কল দিবেন' => 2,
            'সুতি পাঞ্জাবি ২ ডজন' => 24, 'রেশমি চুড়ি ১ ডজন লাগবে' => 1, 'রেশমি চুড়ি ১ ডজন ২টা' => 2, 'রেশমি চুড়ি ২ ডজন' => 2, 'deshi egg 2 dozen' => 2, 'deshi egg 12 pcs' => 1, 'কাপ সেট ৬ পিস' => 1, 'কাপ সেট ৬ পিস ২টা' => 2,
            "পণ্য: সুতি পাঞ্জাবি\nপরিমাণ: ৫০০ গ্রাম" => 1, "পণ্য: সুতি পাঞ্জাবি\nপরিমাণ: দুই" => 2, "পণ্য: সুতি পাঞ্জাবি\nপরিমাণ: ৩" => 3,
            "পণ্য: সুতি পাঞ্জাবি\nপরিমাণ: ৩ (২টা লাল, ১টা কালো)" => 3, "পণ্য: সুতি পাঞ্জাবি\nপরিমাণ: ২ সেট (৬ পিস)" => 2, "পণ্য: সুতি পাঞ্জাবি\nপরিমাণ: ১ ডজন" => 12, "পণ্য: সুতি পাঞ্জাবি\nপরিমাণ: 850 x 2" => 2, "পণ্য: সুতি পাঞ্জাবি\nসাইজ: ৪২ x ২" => 2,
        ] as $body => $pieces) {
            $this->assertSame([$pieces], array_column($this->postJson(self::AT.'/orders/message', ['body' => $body])->assertOk()->json('lines'), 'pieces'), $body);
        }
    }

    public function test_a_polite_line_or_an_empty_one_is_no_name_and_no_address(): void
    {
        $this->inShop(fn () => $this->thing('সুতি পাঞ্জাবি'));
        $read = fn (string $body) => $this->postJson(self::AT.'/orders/message', ['body' => $body])->assertOk();
        foreach (['জি ভাইয়া', 'ওকে আপু', 'plz apu', 'Yes sir', 'শুভ সকাল', 'Cash on delivery', 'হুম', 'Ok thanks', 'জি ধন্যবাদ', 'Ok apu thank you'] as $line) {
            $read("$line\nরিনা আক্তার\n01712345678\nবাসা ৫, বনানী, ঢাকা")->assertJsonPath('name', 'রিনা আক্তার');
            $read("$line\n01712345678\nবাসা ৫, বনানী, ঢাকা")->assertJsonPath('name', null);
        }
        $read("জি এম কাদের\n01712345678\nবাসা ৫, বনানী, ঢাকা")->assertJsonPath('name', 'জি এম কাদের');
        $read("নাম:\nসুতি পাঞ্জাবি\n01712345678")->assertJsonPath('name', null);
        $read("নাম: ______\nঠিকানা: _______\nসুতি পাঞ্জাবি")->assertJsonPath('name', null)->assertJsonPath('address', null)->assertJsonCount(1, 'lines');
        $read("ঠিকানা:\nহাই স্কুলের পাশে, নলডাঙ্গা\n01712345678")->assertJsonPath('address', 'হাই স্কুলের পাশে, নলডাঙ্গা');
        $read("*Name: *Sadia\n01712345678")->assertJsonPath('name', 'Sadia');
        $read("ঠিকানা:\nধন্যবাদ\n01712345678")->assertJsonPath('address', null);
    }

    public function test_every_product_keeps_its_own_number(): void
    {
        $quilt = $this->inShop(fn () => $this->thing('Nakshi quilt'));
        $said = fn (string $body) => array_map(fn (array $line) => [$line['id'], $line['pieces']], $this->postJson(self::AT.'/orders/message', ['body' => $body])->assertOk()->json('lines'));
        $this->assertSame([[$this->sari->id, 1], [$quilt->id, 3]], $said("Rina\n01712345678\ntangail saree 1 ta, nakshi quilt 3 ta"));
        $this->assertSame([[$quilt->id, 2]], $said("nakshi quilt 2 pcs\n5 tar por phone diben"));
    }

    public function test_three_piece_is_a_dress_and_three_pieces_are_a_number(): void
    {
        $set = $this->inShop(fn () => $this->thing('Cotton Three Piece'));
        foreach (['cotton three piece red' => 1, "Product: Cotton Three Piece\nColour: Blue" => 1, 'cotton 3 piece red' => 1, 'cotton three piece 2 ta' => 2, 'cotton three pieces' => 3, 'cotton 3 piece 3 piece' => 3] as $body => $pieces) {
            $this->assertSame([['id' => $set->id, 'pieces' => $pieces]], array_map(fn (array $line) => ['id' => $line['id'], 'pieces' => $line['pieces']], $this->postJson(self::AT.'/orders/message', ['body' => $body])->assertOk()->json('lines')), $body);
        }
    }

    public function test_a_product_without_a_number_is_offered(): void
    {
        [$quilt, $mug] = $this->inShop(fn () => [$this->thing('Nakshi quilt'), $this->thing('Clay mug')]);
        $read = fn (string $body) => array_map(fn (string $list) => array_column($this->postJson(self::AT.'/orders/message', ['body' => $body])->assertOk()->json($list), 'id'), ['lines', 'maybe']);
        $this->assertSame([[$mug->id, $quilt->id], [$this->sari->id]], $read('tangail saree, clay mug 4 ta, nakshi quilt 1 ta'));
        $this->assertSame([[], [$quilt->id, $mug->id]], $read('1) nakshi quilt 2) clay mug'));
    }

    public function test_a_very_odd_message_takes_no_time(): void
    {
        $this->inShop(function (): void {
            Product::query()->insert(array_map(fn (int $i) => ['shop_id' => $this->mine->id, 'name' => "Sari $i", 'status' => 'live'], range(1, 1500)));
            Variant::query()->insert(Product::query()->where('name', 'like', 'Sari %')->pluck('id')->map(fn (int $id) => ['shop_id' => $this->mine->id, 'product_id' => $id, 'price' => 100])->all());
        });
        $this->postJson(self::AT.'/orders/message', ['body' => 'address House 1, '.str_repeat('sari x, ', 240)])->assertOk();
        $started = microtime(true);
        foreach (['address '.str_repeat('house ', 300), str_repeat('0 1 ', 500), str_repeat('নাম', 600), str_repeat('01712345678', 180), str_repeat(', ,', 660), str_repeat('ঠিকানা ', 280), str_repeat("নাম: \n", 330), str_repeat('phone no: ', 200), str_repeat('5টা ', 500), str_repeat('88 0 ', 400), str_repeat('House 1, ', 220)] as $body) {
            $this->postJson(self::AT.'/orders/message', ['body' => $body])->assertOk();
        }
        // Marks without a letter are no message.
        $this->postJson(self::AT.'/orders/message', ['body' => str_repeat("\u{09BC}", 2000)])->assertStatus(422);
        $this->postJson(self::AT.'/orders/message', ['body' => str_repeat('x', 2001)])->assertStatus(422);
        $this->assertLessThan(12, microtime(true) - $started);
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
