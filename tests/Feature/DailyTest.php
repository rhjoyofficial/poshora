<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Catalogue\Claims;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Actions\WriteOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\BuyerHistory;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\FollowUp;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\OrderEvent;
use App\Modules\Orders\Models\Tag;
use App\Modules\Orders\StaffOrder;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

/** Small things of every day: marks, tags, a day to come back, a second number. */
final class DailyTest extends TestCase
{
    private const AT = '/s/rongdhonu';

    private const PHONE = '+8801819336200';

    private const OTHER = '+8801912345678';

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
            $product = Product::query()->create(['name' => 'Tangail saree', 'status' => 'live']);
            $this->sari = Variant::query()->create(['product_id' => $product->id, 'price' => 100000]);
            app(StockBook::class)->move($this->sari->id, Kind::Opening, 50);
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

    /** @param list<string> $steps */
    private function order(array $steps = [], string $phone = self::PHONE, ?string $phone2 = null, string $address = 'House 14, Dhanmondi'): Order
    {
        return $this->inShop(function () use ($steps, $phone, $phone2, $address): Order {
            $order = app(WriteOrder::class)->take(new StaffOrder(new Buyer('Labonee Akter', $phone, $address, 'dhaka', null, $phone2), Basket::of([$this->sari->id => 1]), null, 0, 107000), 'hand', (string) Str::uuid());
            foreach ($steps as $step) {
                $order = app(MoveOrder::class)($order->id, OrderState::from($step), $order->version, true);
            }

            return $order;
        });
    }

    private function now(Order $order): Order
    {
        return $this->inShop(fn () => Order::query()->with('tags')->findOrFail($order->id));
    }

    /** @param list<string> $marks */
    private function uses(array $marks): void
    {
        $this->inShop(fn () => ShopFront::mine()->update(['marks' => $marks]));
    }

    private function as(Role $role): User
    {
        $user = $this->person('+88017120000'.(10 + (int) array_search($role, Role::cases(), true)), 'Staff');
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

    /** @return list<string> */
    private function story(Order $order): array
    {
        return $this->inShop(fn () => array_values(OrderEvent::query()->where('order_id', $order->id)->orderBy('id')->pluck('kind')->all()));
    }

    public function test_a_mark_is_used_only_when_switched_on(): void
    {
        $order = $this->order();
        $put = fn (?string $mark) => $this->post(self::AT."/orders/$order->id/mark", ['mark' => $mark, 'seen' => $this->now($order)->version]);

        $put('busy')->assertSessionHasErrors('seen');
        $this->uses(['busy', 'hold']);
        $put('busy')->assertSessionHasNoErrors();
        $this->assertSame('busy', $this->now($order)->mark?->value);
        // The one of another step does not fit here.
        $this->uses(['busy', 'hold', 'missing']);
        $put('missing')->assertSessionHasErrors('seen');
        $put('something')->assertSessionHasErrors('mark');
        // An old page changes nothing.
        $this->post(self::AT."/orders/$order->id/mark", ['mark' => 'hold', 'seen' => 1])->assertSessionHasErrors('seen');
        $this->assertSame('busy', $this->now($order)->mark?->value);

        // Switched off: the order keeps it, is still found, and it can be taken off.
        $this->uses([]);
        $props = $this->shown('/orders?mark=busy');
        $this->assertSame([$order->id], array_column($props['rows'], 'id'));
        $this->assertSame(['busy'], $props['marks']);
        $put(null)->assertSessionHasNoErrors();
        $this->assertNull($this->now($order)->mark);
        $this->assertSame([], $this->shown('/orders')['marks']);
        $this->assertSame(['written', 'mark_busy', 'mark_off'], $this->story($order));
    }

    public function test_a_mark_goes_with_the_next_step_and_moves_nothing(): void
    {
        $this->uses(['hold', 'missing']);
        $order = $this->order(['confirmed']);
        $level = fn () => $this->inShop(fn () => Variant::query()->with('level')->findOrFail($this->sari->id)->level->only('on_hand', 'held'));
        $before = $level();
        $this->post(self::AT."/orders/$order->id/mark", ['mark' => 'hold', 'seen' => $order->version])->assertSessionHasNoErrors();
        $this->assertSame($before, $level());
        $this->post(self::AT."/orders/$order->id/move", ['to' => 'packed', 'seen' => $this->now($order)->version])->assertSessionHasNoErrors();
        $this->assertNull($this->now($order)->mark);
    }

    public function test_the_database_keeps_the_marks_too(): void
    {
        $this->uses(['hold']);
        $order = $this->order();
        foreach (['busy' => 'PS006', 'missing' => 'PS006', 'nonsense' => 'PS006'] as $mark => $code) {
            try {
                $this->inShop(fn () => DB::transaction(fn () => DB::table('orders')->where('id', $order->id)->update(['mark' => $mark])));
                $this->fail("$mark should have been refused.");
            } catch (QueryException $e) {
                $this->assertSame($code, $e->getCode());
            }
        }
        $this->expectException(QueryException::class);
        $this->uses(['nonsense']);
    }

    public function test_no_answer_marks_with_the_same_tap(): void
    {
        $order = $this->order();
        $this->post(self::AT."/orders/$order->id/happened", ['what' => 'no_answer']);
        $this->assertNull($this->now($order)->mark);
        $this->uses(['no_answer']);
        $this->post(self::AT."/orders/$order->id/happened", ['what' => 'no_answer']);
        $this->assertSame('no_answer', $this->now($order)->mark?->value);
        // A step taken from here still works, with the newest page.
        $this->post(self::AT."/orders/$order->id/move", ['to' => 'confirmed', 'seen' => $this->now($order)->version])->assertSessionHasNoErrors();
    }

    public function test_tags_are_made_on_the_order_and_found_again(): void
    {
        [$one, $two] = [$this->order(), $this->order()];
        $tag = fn (Order $order, array $names) => $this->post(self::AT."/orders/$order->id/tags", ['names' => $names]);

        $tag($one, ['Gift', ' gift ', 'শুক্রবার', '2026'])->assertSessionHasNoErrors();
        $tag($two, ['GIFT'])->assertSessionHasNoErrors();
        $this->assertSame(3, $this->inShop(fn () => Tag::query()->count()));
        $this->assertSame(['2026', 'Gift', 'শুক্রবার'], $this->now($one)->tags->pluck('name')->sort()->values()->all());

        $id = $this->inShop(fn () => Tag::query()->where('name', 'Gift')->value('id'));
        $this->assertSame([$two->id, $one->id], array_column($this->shown("/orders?tag=$id")['rows'], 'id'));
        $tag($two, [])->assertSessionHasNoErrors();
        $this->assertSame([$one->id], array_column($this->shown("/orders?tag=$id")['rows'], 'id'));
        // What lies in the bin is on no list, so the settings do not count it.
        $used = fn (): int => $this->shown('/settings/daily')['tags'][1]['used'];
        $before = $used();
        $this->inShop(fn () => Order::query()->whereKey($one->id)->update(['state' => 'cancelled', 'binned_at' => now()]));
        $this->assertSame($before - 1, $used());
        $this->inShop(fn () => Order::withBinned()->whereKey($one->id)->update(['binned_at' => null, 'state' => 'new']));
        // A tag that is not there means no filter, never an error.
        $this->assertCount(2, $this->shown('/orders?tag=999999')['rows']);
        $this->assertCount(2, $this->shown('/orders?tag[]=1&mark[]=x')['rows']);

        $tag($one, array_fill(0, 11, 'x'))->assertSessionHasErrors('names');
        $tag($one, [str_repeat('x', 31)])->assertSessionHasErrors('names.0');
    }

    public function test_a_shop_has_at_most_fifty_tags(): void
    {
        $order = $this->order();
        $this->inShop(fn () => array_map(fn (int $n) => Tag::query()->create(['kind' => 'order', 'name' => "Tag $n"]), range(1, 49)));
        $this->post(self::AT."/orders/$order->id/tags", ['names' => ['New one', 'New two']])->assertSessionHasErrors('names');
        $this->assertSame([], $this->now($order)->tags->all());
        $this->post(self::AT."/orders/$order->id/tags", ['names' => ['New one', 'tag 1']])->assertSessionHasNoErrors();
        $this->assertCount(2, $this->now($order)->tags);
    }

    public function test_tags_are_renamed_and_removed_in_the_settings(): void
    {
        $order = $this->order();
        $this->post(self::AT."/orders/$order->id/tags", ['names' => ['Gift', 'Friday']]);
        [$gift, $friday] = $this->inShop(fn () => [Tag::query()->where('name', 'Gift')->value('id'), Tag::query()->where('name', 'Friday')->value('id')]);
        $this->assertSame([['id' => $friday, 'name' => 'Friday', 'shown' => false, 'used' => 1], ['id' => $gift, 'name' => 'Gift', 'shown' => false, 'used' => 1]], $this->shown('/settings/daily')['tags']);

        $this->patch(self::AT."/settings/tags/$gift", ['name' => 'friday'])->assertSessionHasErrors('name');
        $this->patch(self::AT."/settings/tags/$gift", ['name' => 'GIFT'])->assertSessionHasNoErrors();
        $this->delete(self::AT."/settings/tags/$friday")->assertSessionHasNoErrors();
        $this->assertSame(['GIFT'], $this->now($order)->tags->pluck('name')->all());

        // A tag of another shop is not there.
        $other = $this->shop($this->person('+8801712000002'), 'karim-store');
        $theirs = $this->inShop(fn () => Tag::query()->create(['kind' => 'order', 'name' => 'Theirs']), $other);
        $this->patch(self::AT."/settings/tags/$theirs->id", ['name' => 'Mine'])->assertNotFound();
        $this->delete(self::AT."/settings/tags/$theirs->id");
        $this->assertSame('Theirs', $this->inShop(fn () => Tag::query()->value('name'), $other));
    }

    public function test_a_day_to_come_back(): void
    {
        $this->travelTo('2027-01-10 20:00:00'); // already the 11th in Dhaka
        [$late, $today, $soon] = [$this->order(), $this->order(['confirmed', 'packed', 'sent', 'delivered']), $this->order()];
        $set = fn (Order $order, string $day, ?string $note = null) => $this->post(self::AT."/orders/$order->id/later", ['day' => $day, 'note' => $note]);

        foreach (['2027-01-10', '2028-02-01', '2027-02-30', 'tomorrow', ''] as $wrong) {
            $set($late, $wrong)->assertSessionHasErrors('day');
        }
        $set($late, '2027-01-11', 'Wants it in blue')->assertSessionHasNoErrors();
        $set($late, '2027-01-11', 'Wants it in blue')->assertSessionHasNoErrors();
        $this->assertSame(['written', 'later'], $this->story($late));
        $set($soon, '2027-01-20')->assertSessionHasNoErrors();
        $this->travelTo('2027-01-12 03:00:00');
        $set($today, '2027-01-12')->assertSessionHasNoErrors();

        $this->assertSame([[$late->id, '2027-01-11'], [$today->id, '2027-01-12'], [$soon->id, '2027-01-20']], array_map(fn (array $row) => [$row['id'], $row['day']], $this->shown('/orders/later')['rows']));
        $this->assertSame(2, $this->shown('')['work']['later']);
        $this->assertSame('Sabrina', $this->shown("/orders/$late->id")['order']['later']['by']);

        $this->delete(self::AT."/orders/$late->id/later", ['list' => true])->assertRedirect(self::AT.'/orders/later');
        $this->delete(self::AT."/orders/$late->id/later")->assertSessionHasNoErrors();
        $this->assertSame(['written', 'later', 'later_done'], $this->story($late));
        $this->assertSame(1, $this->shown('')['work']['later']);
    }

    public function test_a_second_number(): void
    {
        $form = fn (string $second) => ['key' => (string) Str::uuid(), 'source' => 'hand', 'name' => 'Labonee', 'phone' => '01819336200', 'phone2' => $second, 'address' => 'House 14, Dhanmondi', 'area' => 'dhaka', 'total' => 107000, 'lines' => [['id' => $this->sari->id, 'pieces' => 1]]];
        foreach (['01819336200', '+880 1819-336200', '০১৮১৯৩৩৬২০০', '029661234', 'x'] as $wrong) {
            $this->post(self::AT.'/orders', $form($wrong))->assertSessionHasErrors('phone2');
        }
        $this->post(self::AT.'/orders', $form('০১৯১২-৩৪৫৬৭৮'))->assertSessionHasNoErrors();
        $order = $this->inShop(fn () => Order::query()->firstOrFail());
        $this->assertSame(self::OTHER, $order->phone2);
        $this->assertSame('01912345678', $this->shown("/orders/$order->id")['order']['phone2']);
        $this->get(self::AT."/orders/print?paper=label&ids=$order->id")->assertOk()->assertSee('01912345678');

        // Taken out again by a change.
        $this->post(self::AT."/orders/$order->id/change", [...$form(''), 'seen' => $order->version])->assertSessionHasNoErrors();
        $this->assertNull($this->now($order)->phone2);
    }

    public function test_a_second_number_never_speaks_against_its_owner(): void
    {
        $this->order(['confirmed', 'packed', 'sent', 'returned'], self::PHONE, self::OTHER);
        $this->order(['confirmed', 'packed', 'sent', 'delivered'], self::OTHER);
        $said = $this->inShop(fn () => BuyerHistory::of([self::PHONE, self::OTHER]));
        // Anybody can type the number of somebody else there and then refuse the parcel.
        $this->assertSame([[0, 1], [1, 0]], [[$said[self::PHONE]->took, $said[self::PHONE]->returned], [$said[self::OTHER]->took, $said[self::OTHER]->returned]]);
    }

    public function test_the_checkout_asks_for_it_only_when_the_shop_wants_to(): void
    {
        $shop = 'http://rongdhonu.'.config('poshora.shop_domain');
        $send = fn (string $second) => $this->withUnencryptedCookie('basket', (string) $this->sari->id.'.1')->post("$shop/checkout", ['key' => (string) Str::uuid(), 'name' => 'Labonee', 'phone' => '01819336200', 'phone2' => $second, 'address' => 'House 14, Dhanmondi', 'area' => 'dhaka', 'seen_dhaka' => 107000]);

        $send('01912345678');
        $this->assertNull($this->inShop(fn () => Order::query()->latest('id')->value('phone2')));
        $this->inShop(fn () => ShopFront::mine()->update(['ask_phone2' => true]));
        $send('01819336200')->assertStatus(422)->assertSee(__('shopfront.need.phone_same', locale: 'bn'));
        $send('123')->assertStatus(422);
        $send('')->assertStatus(303);
        $send('01912345678')->assertStatus(303);
        $this->assertSame(self::OTHER, $this->inShop(fn () => Order::query()->latest('id')->value('phone2')));
    }

    public function test_the_daily_settings(): void
    {
        $seen = $this->shown('/settings/daily')['values']['seen'];
        $this->post(self::AT.'/settings/daily', ['marks' => ['hold', 'no_answer'], 'ask_phone2' => true, 'seen' => $seen])->assertSessionHasNoErrors();
        $this->assertSame([['no_answer', 'hold'], true], $this->inShop(fn () => array_values(ShopFront::mine()->only('marks', 'ask_phone2'))));
        $this->post(self::AT.'/settings/daily', ['marks' => [], 'ask_phone2' => false, 'seen' => $seen])->assertSessionHasErrors('seen');
        $this->post(self::AT.'/settings/daily', ['marks' => ['x'], 'ask_phone2' => false, 'seen' => $seen])->assertSessionHasErrors('marks.0');
    }

    public function test_who_may_do_what(): void
    {
        $this->uses(['hold']);
        $order = $this->order(['confirmed']);
        $this->post(self::AT."/orders/$order->id/tags", ['names' => ['Gift']]);
        $this->post(self::AT."/orders/$order->id/mark", ['mark' => 'hold', 'seen' => $order->version]);

        $this->as(Role::Packer);
        foreach (['mark' => ['mark' => null, 'seen' => 1], 'tags' => ['names' => []], 'later' => ['day' => '2027-06-01']] as $path => $body) {
            $this->post(self::AT."/orders/$order->id/$path", $body)->assertForbidden();
        }
        $this->get(self::AT.'/orders/later')->assertForbidden();
        $this->get(self::AT.'/settings/daily')->assertForbidden();
        // Who packs sees that it has to wait, and nothing of what others wrote.
        $props = $this->shown("/orders/$order->id?mark=hold");
        $this->assertSame('hold', $props['order']['mark']);
        $this->assertSame([[], [], null], [$props['tags'], $props['marks'], $props['mark']]);
        $this->assertArrayNotHasKey('tags', $props['order']);

        $this->as(Role::OrderStaff);
        $this->post(self::AT."/orders/$order->id/later", ['day' => now()->addDays(3)->format('Y-m-d')])->assertSessionHasNoErrors();
        $this->post(self::AT.'/settings/daily', ['marks' => [], 'ask_phone2' => false, 'seen' => 'x'])->assertForbidden();
        $this->assertSame(1, $this->inShop(fn () => FollowUp::query()->count()));
    }

    public function test_an_order_is_found_from_every_page(): void
    {
        $first = $this->order(phone2: self::OTHER);
        $second = $this->order(phone: '+8801711000222');
        $this->post(self::AT."/orders/$second->id/tags", ['names' => ['Gift']]);
        $find = fn (string $words) => $this->getJson(self::AT.'/find?q='.rawurlencode($words))->assertOk()->json();

        $this->assertSame([$first->id], array_column($find((string) $first->number)['orders'], 'id'));
        $this->assertSame([$first->id], array_column($find('01819336200')['orders'], 'id'));
        // The second number finds it as well, whole or in part.
        $this->assertSame([$first->id], array_column($find('01912345678')['orders'], 'id'));
        $this->assertSame([$first->id], array_column($find('12345678')['orders'], 'id'));
        $this->assertCount(2, $find('labonee')['orders']);
        $this->assertSame('Gift', $find('gift')['tag']['name']);
        $this->assertSame(['orders' => [], 'tag' => null], $find(''));
        $this->getJson(self::AT.'/find?q[]=1')->assertOk()->assertExactJson(['orders' => [], 'tag' => null]);

        // Another shop has its own orders, and who only packs does not look through buyers.
        $other = $this->shop($this->person('+8801712000099', 'Nadia'), 'nadias');
        $this->get("/s/$other->slug/find?q=labonee")->assertNotFound();
        $this->as(Role::Packer);
        $this->getJson(self::AT.'/find?q=labonee')->assertForbidden();
    }

    public function test_the_window_shows_at_most_eight(): void
    {
        foreach (range(1, 9) as $i) {
            $this->order(phone: '+880171100020'.$i);
        }
        $this->assertCount(8, $this->getJson(self::AT.'/find?q=labonee')->json('orders'));
    }

    public function test_orders_that_belong_together_are_shown_with_the_reason(): void
    {
        $order = $this->order(phone2: self::OTHER);
        $same = $this->order(address: 'Another house, Mirpur 10');
        $turned = $this->order(phone: self::OTHER, address: 'Uttara sector 7, road 12');
        // The same place, written in another way.
        $near = $this->order(phone: '+8801711000222', address: 'HOUSE-১৪,  dhanmondi.');
        $this->order(phone: '+8801711000333', address: 'Banani 11, house 90');

        $around = $this->shown("/orders/$order->id")['order']['around'];
        $this->assertEqualsCanonicalizing([[$same->id, 'phone'], [$turned->id, 'phone'], [$near->id, 'address']], array_map(fn (array $one) => [$one['id'], $one['why']], $around));

        $this->inShop(fn () => app(MoveOrder::class)($order->id, OrderState::Confirmed, $order->version, true));
        $this->as(Role::Packer);
        $this->assertArrayNotHasKey('around', $this->shown("/orders/$order->id")['order']);
    }

    public function test_a_short_or_a_shared_address_joins_nobody(): void
    {
        $this->order(phone: '+8801711000222', address: 'Mirpur 10');
        $short = $this->order(address: 'Mirpur 10');
        $this->assertSame([], $this->shown("/orders/$short->id")['order']['around']);

        foreach (range(10, 30) as $i) {
            $this->order(phone: '+88017110002'.$i, address: 'New Market, gate 2, Dhaka');
        }
        $market = $this->order(phone: '+8801711000999', address: 'New Market, gate 2, Dhaka');
        $this->assertSame([], $this->shown("/orders/$market->id")['order']['around']);
    }

    public function test_the_owner_takes_things_out_of_the_menu_and_locks_nothing(): void
    {
        $this->post(self::AT.'/settings/menu', ['off' => ['payouts', 'stock']])->assertSessionHasNoErrors();
        $this->assertSame(['stock', 'payouts'], $this->shown('/orders')['shop']['menus_off']);
        $this->get(self::AT.'/stock')->assertOk();

        foreach ([['orders'], ['settings'], ['stock', 'stock'], ['x'], 'stock'] as $wrong) {
            $this->post(self::AT.'/settings/menu', ['off' => $wrong])->assertSessionHasErrors();
        }
        $this->assertSame(['stock', 'payouts'], $this->mine->refresh()->menus_off);
        $this->post(self::AT.'/settings/menu', ['off' => []])->assertSessionHasNoErrors();
        $this->assertSame([], $this->mine->refresh()->menus_off);

        $this->as(Role::OrderStaff);
        $this->post(self::AT.'/settings/menu', ['off' => ['stock']])->assertForbidden();
    }

    public function test_a_tag_is_looked_for_in_every_state(): void
    {
        $sent = $this->order(['confirmed', 'packed', 'sent']);
        $new = $this->order();
        foreach ([$sent, $new] as $order) {
            $this->post(self::AT."/orders/$order->id/tags", ['names' => ['Gift']])->assertSessionHasNoErrors();
        }
        $id = $this->getJson(self::AT.'/find?q=gift')->assertOk()->json('tag.id');
        $this->assertSame([$new->id, $sent->id], array_column($this->shown("/orders?tag=$id")['rows'], 'id'));
    }

    public function test_more_orders_than_fit_are_said_as_more(): void
    {
        foreach (range(1, 21) as $i) {
            $this->order();
        }
        $last = $this->order();
        $seen = $this->shown("/orders/$last->id")['order'];
        $this->assertCount(20, $seen['around']);
        $this->assertStringStartsWith('~', $seen['around_more']);
        $this->inShop(fn () => Order::query()->orderBy('id')->limit(1)->update(['binned_at' => now(), 'state' => 'cancelled']));
        $seen = $this->shown("/orders/$last->id")['order'];
        $this->assertCount(20, $seen['around']);
        $this->assertNull($seen['around_more']);
    }

    public function test_letters_that_the_database_sees_as_the_same_are_one_tag(): void
    {
        $order = $this->order();
        $this->post(self::AT."/orders/$order->id/tags", ['names' => ['ΟΔΟΣ', 'οδοσ']])->assertSessionHasNoErrors();
        $this->assertCount(1, $this->now($order)->tags);
    }

    public function test_a_refusal_speaks_the_language_of_the_page_and_names_no_field_of_ours(): void
    {
        $order = $this->order();
        $tag = $this->inShop(fn () => Tag::query()->create(['kind' => 'product', 'name' => 'Eid'])->id);
        $product = $this->sari->product_id;
        $tries = [
            ['POST', "/orders/$order->id/later", ['day' => '']], ['POST', "/orders/$order->id/tags", ['names' => array_map(fn (int $i) => "T$i", range(1, 11))]],
            ['POST', "/products/$product", ['name' => 'Saree', 'status' => 'live', 'tags' => array_map(fn (int $i) => "T$i", range(1, 11)), 'variants' => [['price' => '10', 'grams' => '40']]]],
            ['PATCH', "/settings/tags/$tag", ['name' => '']], ['POST', "/orders/$order->id/part", ['seen' => 1, 'took' => '1', 'back' => [1 => '5000']]],
        ];
        foreach (['bn', 'en'] as $locale) {
            $this->owner->update(['locale' => $locale]);
            foreach ($tries as [$how, $path, $data]) {
                $said = Arr::flatten($this->actingAs($this->owner->refresh())->json($how, self::AT.$path, $data)->assertUnprocessable()->json('errors'));
                $this->assertNotSame([], $said, $path);
                foreach ($said as $one) {
                    $this->assertDoesNotMatchRegularExpression('/\.\d|\bgrams\b|\bnames\b|variants|validation\./', $one);
                    $locale === 'en' ? $this->assertDoesNotMatchRegularExpression('/\p{Bengali}|the the/iu', $one) : $this->assertMatchesRegularExpression('/^[^A-Za-z]+$/', $one);
                }
            }
        }
    }

    public function test_a_tag_that_names_an_illness_is_not_shown_to_buyers(): void
    {
        foreach (['For diabetes', 'ডায়াবেটিস রোগীর জন্য', 'ব্যথার জন্য', 'গ্যাস্ট্রিক', 'Immunity', 'Cures cough'] as $name) {
            $this->assertNotSame([], Claims::inTag($name), $name);
        }
        foreach (['Eid', 'নতুন', 'Cotton', 'Heart shape', 'Pressure cooker', 'Diabetes machine', 'বাচ্চাদের', 'Kidney beans', 'Winter', 'লাল'] as $name) {
            $this->assertSame([], Claims::inTag($name), $name);
        }
        $id = $this->inShop(fn () => Tag::query()->create(['kind' => 'product', 'name' => 'For diabetes'])->id);
        $this->patch(self::AT."/settings/tags/$id", ['shown' => true])->assertSessionHasErrors();
        $this->assertFalse($this->inShop(fn () => Tag::query()->findOrFail($id)->shown));
    }
}
