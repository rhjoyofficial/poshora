<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Buying\Actions\UndoPurchase;
use App\Modules\Buying\Models\Purchase;
use App\Modules\Buying\Models\Supplier;
use App\Modules\Buying\Models\SupplierMove;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Actions\WriteOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\StaffOrder;
use App\Modules\Profit\Models\CostEntry;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Page;
use OpenSpout\Reader\XLSX\Reader;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

/** The pages for purchases and accounts, as the people of a shop use them. */
final class AccountsPagesTest extends TestCase
{
    private const AT = '/s/rongdhonu';

    private User $owner;

    private Shop $mine;

    private int $saree;

    private int $bag;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->person();
        $this->mine = $this->shop($this->owner);
        $this->actingAs($this->owner);
        [$this->saree, $this->bag] = [$this->sizeOf('Saree', 185000), $this->sizeOf('Bag', 48000)];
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

    private function sizeOf(string $name, int $price, ?Shop $shop = null): int
    {
        return $this->inShop(fn () => Variant::query()->create(['product_id' => Product::query()->create(['name' => $name, 'status' => 'live'])->id, 'price' => $price])->id, $shop);
    }

    /** @param array<string, bool> $changes permission => allowed */
    private function as(Role $role, array $changes = []): void
    {
        $user = $this->person('+88017120001'.str_pad((string) (DB::table('users')->count() + 1), 2, '0', STR_PAD_LEFT), 'Staff');
        $seat = $this->seat($this->mine, $user, $role);
        foreach ($changes as $permission => $allowed) {
            $this->inShop(fn () => $seat->adjustments()->create(['permission' => $permission, 'allowed' => $allowed]));
        }
        $this->actingAs($user);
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

    /** React keeps these two names for itself: a page would never get them. */
    public function test_no_page_is_given_a_name_that_react_keeps(): void
    {
        $bought = $this->buy();
        foreach (['/purchases', '/purchases/new', "/purchases/$bought->id", '/purchases/suppliers', '/purchases/suppliers/'.$this->inShop(fn () => Supplier::query()->value('id')), '/accounts', '/accounts/products', '/accounts/costs', '/accounts/missing'] as $page) {
            $this->assertSame([], array_intersect(['key', 'ref'], array_keys($this->shown($page))), $page);
        }
    }

    /**
     * @param  array<string, mixed>  $change
     * @return array<string, mixed>
     */
    private function form(array $change = []): array
    {
        return [
            'key' => (string) Str::uuid(), 'day' => now('Asia/Dhaka')->format('Y-m-d'), 'supplier' => null, 'new_supplier' => 'Habib Tant Ghor', 'transport' => '300', 'paid' => '5000', 'how' => 'bkash',
            'bill' => 'B-17', 'note' => '', 'lines' => [['id' => $this->saree, 'pieces' => '10', 'amount' => '12,000'], ['id' => $this->bag, 'pieces' => '5', 'amount' => '1500.50']], ...$change,
        ];
    }

    private function buy(): Purchase
    {
        $this->post(self::AT.'/purchases', $this->form())->assertSessionHasNoErrors();

        return $this->inShop(fn () => Purchase::query()->latest('id')->firstOrFail());
    }

    private function due(): int
    {
        return $this->inShop(fn () => (int) Supplier::query()->sum('due'));
    }

    private function pieces(int $variant): int
    {
        return (int) $this->inShop(fn () => DB::table('stock_levels')->where('variant_id', $variant)->value('on_hand'));
    }

    private function delivered(int $variant, int $price): Order
    {
        return $this->inShop(function () use ($variant, $price): Order {
            $order = app(WriteOrder::class)->take(new StaffOrder(new Buyer('Labonee', '+8801819336200', 'House 14', 'dhaka'), Basket::of([$variant => 1]), 7000, 0, $price + 7000), 'hand', (string) Str::uuid());
            foreach ([OrderState::Confirmed, OrderState::Packed, OrderState::Sent, OrderState::Delivered] as $to) {
                $order = app(MoveOrder::class)($order->id, $to, $order->version, true);
            }

            return $order;
        });
    }

    public function test_only_the_right_people_get_in(): void
    {
        $bought = $this->buy();
        $supplier = $this->inShop(fn () => Supplier::query()->value('id'));
        $buying = ['/purchases', '/purchases/new', '/purchases/goods?q=s', '/purchases/suppliers', "/purchases/suppliers/$supplier", "/purchases/$bought->id"];
        $money = ['/accounts', '/accounts/products', '/accounts/costs', '/accounts/missing', '/accounts/file'];
        $posts = ['/purchases', "/purchases/$bought->id/undo", "/purchases/$bought->id/back", '/purchases/suppliers', "/purchases/suppliers/$supplier", "/purchases/suppliers/$supplier/money"];
        $spends = ['/accounts/costs', '/accounts/costs/1/undo', "/accounts/missing/$this->saree", '/accounts/charges'];

        foreach ([[Role::Manager, true, true], [Role::OrderStaff, false, false], [Role::Packer, false, false], [Role::Accounts, false, true]] as [$role, $buys, $counts]) {
            $this->as($role);
            foreach ([[$buying, $buys], [$money, $counts]] as [$pages, $may]) {
                foreach ($pages as $page) {
                    $this->get(self::AT.$page)->assertStatus($may ? 200 : 403);
                }
            }
            foreach ([[$posts, $buys], [$spends, $counts]] as [$pages, $may]) {
                foreach ($may ? [] : $pages as $page) {
                    $this->post(self::AT.$page)->assertForbidden();
                }
            }
        }
        // A stranger is not told that the shop is there.
        $this->actingAs($this->person('+8801712000099'));
        foreach ([...$buying, ...$money] as $page) {
            $this->get(self::AT.$page)->assertNotFound();
        }
        $this->assertSame([10, 5], [$this->pieces($this->saree), $this->pieces($this->bag)]);
    }

    public function test_who_buys_but_may_not_see_costs_is_not_told_them(): void
    {
        $this->buy();
        $this->assertSame(122667, (int) $this->getJson(self::AT.'/purchases/goods?q=saree')->assertOk()->json('0.cost'));
        $this->assertNotNull($this->shown("/purchases/new?variant=$this->saree")['lines'][0]['cost']);

        $this->as(Role::Manager, [Permission::Costs->value => false]);
        $this->getJson(self::AT.'/purchases/goods?q=saree')->assertOk()->assertJsonPath('0.name', 'Saree')->assertJsonPath('0.free', 10)->assertJsonPath('0.cost', null);
        $this->assertNull($this->shown("/purchases/new?variant=$this->saree")['lines'][0]['cost']);
        $this->get(self::AT.'/accounts')->assertForbidden();
    }

    public function test_a_purchase_is_written_once_and_shown(): void
    {
        $form = $this->form();
        foreach ([1, 2] as $tap) {
            $this->post(self::AT.'/purchases', $form)->assertSessionHasNoErrors()->assertRedirect();
        }
        $this->assertSame([1, 10, 5, 880050], [$this->inShop(fn () => Purchase::query()->count()), $this->pieces($this->saree), $this->pieces($this->bag), $this->due()]);

        $list = $this->shown('/purchases');
        $this->assertSame([880050, 'Habib Tant Ghor', 1380050, 15, false], [$list['due'], $list['rows'][0]['supplier'], $list['rows'][0]['total'], (int) $list['rows'][0]['pieces'], $list['rows'][0]['undone']]);
        $one = $this->shown('/purchases/'.$list['rows'][0]['id'])['purchase'];
        $this->assertSame([1350050, 30000, 500000, 'bkash', 'B-17', 'Sabrina'], [$one['goods'], $one['transport'], $one['paid'], $one['how'], $one['bill'], $one['by']]);
        $this->assertSame(30000, array_sum(array_column($one['lines'], 'share')));
        foreach (['b-17' => 1, 'habib' => 1, 'saree' => 1, '%' => 0, 'nobody' => 0] as $words => $count) {
            $this->assertCount($count, $this->shown('/purchases?q='.urlencode((string) $words))['rows'], (string) $words);
        }
        // The same name is the same supplier.
        $this->post(self::AT.'/purchases', $this->form(['new_supplier' => 'habib tant ghor', 'paid' => '']))->assertSessionHasNoErrors();
        $this->assertSame(1, $this->inShop(fn () => Supplier::query()->count()));
    }

    public function test_the_market_is_paid_at_once(): void
    {
        $this->post(self::AT.'/purchases', $this->form(['new_supplier' => '', 'paid' => '1', 'how' => null]))->assertSessionHasErrors(['how' => __('buying.how_missing')]);
        $this->post(self::AT.'/purchases', $this->form(['new_supplier' => '', 'paid' => '1', 'how' => 'cash']))->assertSessionHasNoErrors();
        $this->assertSame([1380050, null, 0], $this->inShop(fn () => [Purchase::query()->firstOrFail()->paid, Purchase::query()->firstOrFail()->supplier_id, Supplier::query()->count()]));
    }

    public function test_a_wrong_form_is_answered_at_the_field_and_changes_nothing(): void
    {
        $theirs = $this->sizeOf('Theirs', 100, $this->shop($this->person('+8801712000098'), 'karim-store'));
        $line = fn (mixed $id, mixed $pieces = '1', mixed $amount = '100') => ['lines' => [['id' => $id, 'pieces' => $pieces, 'amount' => $amount]]];
        foreach ([
            'lines' => [['lines' => []], $line($theirs), $line(999999), ['lines' => 'x']],
            'lines.0.pieces' => [$line($this->saree, '0'), $line($this->saree, '1.5'), $line($this->saree, '-3'), $line($this->saree, '1000001')],
            'lines.0.amount' => [$line($this->saree, '1', ''), $line($this->saree, '1', '0'), $line($this->saree, '1', '-5'), $line($this->saree, '1', '12,50')],
            'day' => [['day' => now('Asia/Dhaka')->addDay()->format('Y-m-d')], ['day' => '2020-01-01'], ['day' => 'today'], ['day' => ['x']]],
            'paid' => [['paid' => '99999'], ['paid' => 'much']], 'transport' => [['transport' => '-1']], 'how' => [['how' => 'gold'], ['how' => null]],
            'new_supplier' => [['new_supplier' => str_repeat('a', 81)]], 'supplier' => [['supplier' => 999999, 'new_supplier' => '']], 'key' => [['key' => 'x']],
        ] as $field => $all) {
            foreach ($all as $i => $change) {
                $this->post(self::AT.'/purchases', $this->form($change))->assertSessionHasErrors($field, null, 'default');
                session()->forget('errors');
            }
        }
        $twice = [['id' => $this->saree, 'pieces' => '1', 'amount' => '1'], ['id' => $this->saree, 'pieces' => '2', 'amount' => '1']];
        $this->post(self::AT.'/purchases', $this->form(['lines' => $twice]))->assertSessionHasErrors('lines.0.id');
        $this->assertSame([0, 0, 0], [$this->inShop(fn () => Purchase::query()->count()), $this->pieces($this->saree), $this->inShop(fn () => Supplier::query()->count())]);
    }

    public function test_goods_go_back_and_a_wrong_purchase_is_undone(): void
    {
        $bought = $this->buy();
        $at = self::AT."/purchases/$bought->id";
        $day = now('Asia/Dhaka')->format('Y-m-d');
        $this->post("$at/back", ['seen' => 0, 'day' => $day, 'pieces' => [$this->saree => '', $this->bag => '0']])->assertSessionHasErrors(['pieces' => __('buying.nothing_back')]);
        $this->post("$at/back", ['seen' => 0, 'day' => $day, 'pieces' => [$this->saree => '11']])->assertSessionHasErrors('pieces');
        $this->post("$at/back", ['seen' => 0, 'day' => $day, 'pieces' => [$this->saree => '2']])->assertSessionHasNoErrors();
        $this->assertSame([8, 880050 - 240000], [$this->pieces($this->saree), $this->due()]);
        // A second tap was made on what is not true any more.
        $this->post("$at/back", ['seen' => 0, 'day' => $day, 'pieces' => [$this->saree => '2']])->assertSessionHasErrors('pieces');
        $this->post("$at/undo", ['why' => 'Wrong bill'])->assertSessionHasErrors('why');
        $this->assertSame([2, 240000], [$this->shown("/purchases/$bought->id")['purchase']['gone'], $this->shown("/purchases/$bought->id")['purchase']['gone_amount']]);

        $other = $this->buy();
        $this->post(self::AT."/purchases/$other->id/undo", ['why' => ''])->assertSessionHasErrors(['why' => __('buying.why_missing')]);
        $this->post(self::AT."/purchases/$other->id/undo", ['why' => 'Wrong bill'])->assertSessionHasNoErrors();
        $this->assertSame([8, 640050, 'Wrong bill'], [$this->pieces($this->saree), $this->due(), $this->shown("/purchases/$other->id")['purchase']['undone_why']]);
        $this->post(self::AT.'/purchases/999999/undo', ['why' => 'x'])->assertNotFound();
    }

    public function test_a_supplier_is_kept_and_paid(): void
    {
        $this->post(self::AT.'/purchases/suppliers', ['name' => 'Habib', 'phone' => '12'])->assertSessionHasErrors('phone');
        $this->post(self::AT.'/purchases/suppliers', ['name' => 'Habib', 'phone' => '01819-336200', 'note' => 'Tangail'])->assertSessionHasNoErrors();
        $this->post(self::AT.'/purchases/suppliers', ['name' => 'HABIB'])->assertSessionHasErrors(['name' => __('buying.name_taken')]);
        $id = $this->inShop(fn () => Supplier::query()->value('id'));
        $at = self::AT."/purchases/suppliers/$id";
        $page = $this->shown("/purchases/suppliers/$id");
        $money = fn (array $change) => $this->post("$at/money", ['kind' => 'payment', 'amount' => '500', 'day' => $page['today'], 'how' => 'cash', 'note' => '', 'key' => (string) Str::uuid(), ...$change]);

        $money(['kind' => 'opening', 'amount' => '4,000', 'how' => null])->assertSessionHasNoErrors();
        $key = (string) Str::uuid();
        $money(['key' => $key])->assertSessionHasNoErrors();
        $money(['key' => $key])->assertSessionHasNoErrors();
        $money(['how' => null])->assertSessionHasErrors('how');
        $money(['kind' => 'corrected', 'how' => null])->assertSessionHasErrors('note');
        $money(['kind' => 'corrected', 'less' => true, 'amount' => '100', 'how' => null, 'note' => 'Counted together'])->assertSessionHasNoErrors();
        $money(['kind' => 'purchase'])->assertSessionHasErrors('kind');
        $this->assertSame([340000, 3], [$this->due(), $this->inShop(fn () => SupplierMove::query()->count())]);
        $this->assertSame([[-10000, 340000], [-50000, 350000], [400000, 400000]], array_map(fn (array $move) => [$move['amount'], $move['after']], $this->shown("/purchases/suppliers/$id")['moves']));

        $this->post($at, ['name' => 'Habib Mia', 'phone' => '', 'note' => '', 'seen' => $page['supplier']['seen']])->assertSessionHasNoErrors();
        $this->post($at, ['name' => 'Karim Mia', 'phone' => '', 'note' => '', 'seen' => $page['supplier']['seen']])->assertSessionHasErrors();
        $this->assertSame('Habib Mia', $this->inShop(fn () => Supplier::query()->value('name')));
        $this->assertCount(1, $this->shown('/purchases/suppliers?q=mia')['rows']);
    }

    public function test_a_new_supplier_needs_a_name(): void
    {
        foreach (['', '   '] as $name) {
            $this->post(self::AT.'/purchases', $this->form(['is_new' => true, 'new_supplier' => $name, 'paid' => '', 'how' => 'cash']))->assertSessionHasErrors(['new_supplier' => __('buying.supplier_name')]);
        }
        $this->assertSame(0, $this->inShop(fn () => Purchase::query()->count()));
    }

    public function test_a_form_that_was_put_right_is_answered(): void
    {
        $key = (string) Str::uuid();
        $this->post(self::AT.'/purchases', $this->form(['key' => $key]))->assertSessionHasNoErrors();
        $this->post(self::AT.'/purchases', $this->form(['key' => $key]))->assertSessionHasNoErrors();
        $this->post(self::AT.'/purchases', $this->form(['key' => $key, 'transport' => '5']))->assertSessionHasErrors(['key' => __('buying.refused.twice')]);
        $cost = ['key' => $key, 'day' => now('Asia/Dhaka')->format('Y-m-d'), 'kind' => 'staff', 'product' => null, 'note' => null];
        $this->post(self::AT.'/accounts/costs', [...$cost, 'amount' => '50'])->assertSessionHasNoErrors();
        $this->post(self::AT.'/accounts/costs', [...$cost, 'amount' => '500'])->assertSessionHasErrors('amount');
        $this->assertSame(1, $this->inShop(fn () => Purchase::query()->count()));
    }

    public function test_odd_answers_about_goods_that_go_back(): void
    {
        $bought = $this->buy();
        $day = now('Asia/Dhaka')->format('Y-m-d');
        $this->post(self::AT."/purchases/$bought->id/back", ['seen' => 0, 'day' => $day, 'pieces' => ['x' => '1']])->assertSessionHasErrors(['pieces' => __('buying.nothing_back')]);
        $this->post(self::AT."/purchases/$bought->id/back", ['seen' => 0, 'day' => now('Asia/Dhaka')->subMonth()->format('Y-m-d'), 'pieces' => [$this->saree => '1']])->assertSessionHasErrors(['day' => __('buying.refused.early')]);
    }

    public function test_a_first_price_that_was_typed_wrong_is_put_right_everywhere(): void
    {
        $this->inShop(fn () => app(StockBook::class)->move($this->saree, Kind::Opening, 5));
        $order = $this->delivered($this->saree, 185000);
        $this->post(self::AT.'/accounts/charges', ['orders' => [$order->id], 'charge' => '110']);
        $this->post(self::AT."/accounts/missing/$this->saree", ['cost' => '12'])->assertSessionHasNoErrors();
        $this->inShop(fn () => app(StockBook::class)->move($this->saree, Kind::Bought, 4, totalCost: 520000));
        $this->assertSame(1200, $this->shown('/accounts')['khata']['goods']);
        $filled = $this->shown('/accounts/missing')['filled'];
        $this->assertSame([['Saree', 1200]], array_map(fn (array $row) => [$row['name'], $row['cost']], $filled));

        $at = self::AT."/accounts/filled/{$filled[0]['id']}";
        $this->post($at, ['cost' => '0'])->assertSessionHasErrors('cost');
        foreach (['1100' => 110000, '1200' => 120000] as $typed => $cost) {
            $this->post($at, ['cost' => $typed])->assertSessionHasNoErrors();
            $this->assertSame([$cost, $cost], [$this->shown('/accounts')['khata']['goods'], $this->shown('/accounts/missing')['filled'][0]['cost']]);
        }
        // Four of the first, four of the later ones.
        $this->assertSame('125000.0000', $this->inShop(fn () => DB::table('stock_levels')->where('variant_id', $this->saree)->value('unit_cost')));
        $this->post(self::AT.'/accounts/filled/999999', ['cost' => '5'])->assertNotFound();
        $this->as(Role::Packer);
        $this->post($at, ['cost' => '5'])->assertForbidden();
    }

    public function test_a_first_price_is_put_right_also_when_a_wrong_purchase_was_undone_before_it(): void
    {
        $this->inShop(fn () => app(StockBook::class)->move($this->saree, Kind::Opening, 5));
        $order = $this->delivered($this->saree, 185000);
        $this->post(self::AT.'/accounts/charges', ['orders' => [$order->id], 'charge' => '110']);
        // Undone, and sent back in two parts: neither purchase left a price.
        $wrong = $this->buy();
        $this->inShop(fn () => app(UndoPurchase::class)($wrong->id, 'Typed wrong'));
        $gone = $this->buy();
        foreach ([0 => '4', 4 => '6'] as $seen => $pieces) {
            $this->post(self::AT."/purchases/$gone->id/back", ['seen' => $seen, 'day' => now('Asia/Dhaka')->format('Y-m-d'), 'pieces' => [$this->saree => $pieces]])->assertSessionHasNoErrors();
        }
        $this->post(self::AT."/accounts/missing/$this->saree", ['cost' => '10'])->assertSessionHasNoErrors();
        $this->assertSame(1000, $this->shown('/accounts')['khata']['goods']);

        $filled = $this->shown('/accounts/missing')['filled'];
        $this->assertSame([['Saree', 1000]], array_map(fn (array $row) => [$row['name'], $row['cost']], $filled));
        $this->post(self::AT."/accounts/filled/{$filled[0]['id']}", ['cost' => '1000'])->assertSessionHasNoErrors();
        $this->assertSame(100000, $this->shown('/accounts')['khata']['goods']);

        // A purchase of which one piece stayed did leave a price.
        $this->inShop(function (): void {
            $book = app(StockBook::class);
            $book->move($this->bag, Kind::Opening, 5);
            $book->move($this->bag, Kind::Damaged, -1);
            $book->move($this->bag, Kind::Bought, 3, ref: ['purchase', 999], totalCost: 90000);
            $book->move($this->bag, Kind::SentBack, -2, ref: ['purchase', 999], totalCost: 60000);
            $book->move($this->bag, Kind::Cost, 0, 40000);
        });
        $this->assertCount(1, $this->shown('/accounts/missing')['filled']);
    }

    public function test_an_old_charge_is_kept_when_it_is_put_right(): void
    {
        $this->inShop(fn () => app(StockBook::class)->move($this->saree, Kind::Opening, 5));
        $order = $this->delivered($this->saree, 185000);
        foreach (['60', '600', '600'] as $charge) {
            $this->post(self::AT.'/accounts/charges', ['orders' => [$order->id], 'charge' => $charge])->assertSessionHasNoErrors();
        }
        $kept = $this->inShop(fn () => DB::table('audit_entries')->where('action', 'order_cost.changed')->get(['before', 'after', 'subject_id']));
        $this->assertCount(1, $kept);
        $this->assertSame([6000, 60000, $order->id], [json_decode($kept[0]->before)->amount, json_decode($kept[0]->after)->amount, $kept[0]->subject_id]);
    }

    public function test_a_month_grows_from_what_was_missing(): void
    {
        $this->inShop(function (): void {
            app(StockBook::class)->move($this->saree, Kind::Opening, 5);
            app(StockBook::class)->move($this->bag, Kind::Opening, 5);
        });
        $order = $this->delivered($this->saree, 185000);
        $bag = $this->delivered($this->bag, 48000);
        $khata = $this->shown('/accounts')['khata'];
        $this->assertSame([0, 0, ['cost' => 2, 'charge' => 0, 'damaged' => 0]], [$khata['delivered'], $khata['left'], $khata['missing']]);
        $this->assertEqualsCanonicalizing(['Bag', 'Saree'], array_column($this->shown('/accounts/missing')['sizes'], 'name'));
        $this->assertNull($this->shown("/orders/$order->id")['earned']['left']);

        $this->post(self::AT."/accounts/missing/$this->saree", ['cost' => 'much'])->assertSessionHasErrors('cost');
        $this->post(self::AT."/accounts/missing/$this->saree", ['cost' => '1200'])->assertSessionHasNoErrors();
        $this->post(self::AT."/accounts/missing/$this->saree", ['cost' => '1300'])->assertSessionHasErrors(['cost' => __('profit.cost_there')]);
        $page = $this->shown('/accounts/missing');
        $this->assertSame([$order->id], array_column($page['orders'], 'id'));
        $this->post(self::AT.'/accounts/charges', ['orders' => [$order->id, $bag->id], 'charge' => ''])->assertSessionHasErrors('charge');
        $this->post(self::AT.'/accounts/charges', ['orders' => [$order->id, 999999], 'charge' => '110'])->assertSessionHasNoErrors()->assertSessionHas('note', __('profit.charges_saved', ['count' => 1]));

        $khata = $this->shown('/accounts')['khata'];
        $this->assertSame([1, 192000, 120000, 11000, 61000], [$khata['delivered'], $khata['sales'], $khata['goods'], $khata['courier'], $khata['left']]);
        $earned = $this->shown("/orders/$order->id")['earned'];
        $this->assertSame([61000, 'person', true], [$earned['left'], $earned['source'], $earned['sure']]);
        $products = $this->shown('/accounts/products');
        $this->assertSame([['Saree', 61000]], array_map(fn (array $row) => [$row['name'], $row['left']], $products['rows']));

        // Who may not see costs sees the order, and nothing about what it left.
        $this->as(Role::OrderStaff);
        $this->assertNull($this->shown("/orders/$order->id")['earned']);
    }

    public function test_a_cost_is_written_once_and_taken_off_with_a_reason(): void
    {
        $today = now('Asia/Dhaka')->format('Y-m-d');
        $form = ['key' => (string) Str::uuid(), 'day' => $today, 'kind' => 'staff', 'amount' => '8,000', 'product' => null, 'note' => 'Rina'];
        foreach ([1, 2] as $tap) {
            $this->post(self::AT.'/accounts/costs', $form)->assertSessionHasNoErrors();
        }
        $theirs = $this->inShop(fn () => Product::query()->create(['name' => 'Theirs'])->id, $this->shop($this->person('+8801712000097'), 'karim-store'));
        foreach (['kind' => ['kind' => 'gold'], 'amount' => ['amount' => '0'], 'day' => ['day' => '2001-01-01'], 'product' => ['kind' => 'ads', 'product' => $theirs]] as $field => $change) {
            $this->post(self::AT.'/accounts/costs', [...$form, 'key' => (string) Str::uuid(), ...$change])->assertSessionHasErrors($field);
        }
        $page = $this->shown('/accounts/costs');
        $this->assertSame([800000, 1, null], [$page['sum'], count($page['rows']), $page['rows'][0]['undone']]);

        $id = $page['rows'][0]['id'];
        $this->post(self::AT."/accounts/costs/$id/undo", ['why' => ''])->assertSessionHasErrors('why');
        foreach ([1, 2] as $tap) {
            $this->post(self::AT."/accounts/costs/$id/undo", ['why' => 'Twice'])->assertSessionHasNoErrors();
        }
        $page = $this->shown('/accounts/costs');
        $this->assertSame([0, 'Twice', 2], [$page['sum'], $page['rows'][0]['undone']['why'], $this->inShop(fn () => CostEntry::query()->count())]);
        // A counter line cannot be countered itself.
        $counter = $this->inShop(fn () => CostEntry::query()->whereNotNull('undoes')->value('id'));
        $this->post(self::AT."/accounts/costs/$counter/undo", ['why' => 'x'])->assertNotFound();
    }

    /** @return array<string, list<array<mixed>>> sheet => rows */
    private function excel(): array
    {
        $answer = $this->get(self::AT.'/accounts/file')->assertOk()->baseResponse;
        $this->assertInstanceOf(BinaryFileResponse::class, $answer);
        $reader = new Reader;
        $reader->open($answer->getFile()->getPathname());
        $all = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $all[$sheet->getName()][] = $row->toArray();
            }
        }
        $reader->close();

        return $all;
    }

    public function test_the_excel_file_tells_each_person_only_what_they_may_see(): void
    {
        app()->setLocale('en');
        $this->owner->update(['locale' => 'en']);
        $this->buy();
        $this->inShop(fn () => Product::query()->where('name', 'Bag')->update(['name' => '=1+1']));
        $this->delivered($this->bag, 48000);
        $all = $this->excel();
        $this->assertSame(['Month', 'Products', 'Orders', 'Costs', 'Purchases'], array_keys($all));
        $this->assertStringContainsString('Habib Tant Ghor', (string) json_encode($all));
        // A name is a name and no formula.
        $path = $this->get(self::AT.'/accounts/file')->baseResponse;
        $this->assertInstanceOf(BinaryFileResponse::class, $path);
        $this->assertStringNotContainsString('<f>', (string) file_get_contents('zip://'.$path->getFile()->getPathname().'#xl/worksheets/sheet2.xml'));

        $this->as(Role::Accounts);
        $theirs = $this->excel();
        $this->assertCount(4, $theirs);
        $this->assertStringNotContainsString('Habib', (string) json_encode($theirs));
        $this->assertStringNotContainsString('B-17', (string) json_encode($theirs));

        $this->as(Role::Manager, [Permission::Reports->value => false]);
        $this->get(self::AT.'/accounts/file')->assertForbidden();
    }

    public function test_strange_months_and_other_shops_open_nothing(): void
    {
        $bought = $this->buy();
        foreach (['2026-13', 'x', '1999-01', '2999-01', '2026-1', "2026-01' or 1=1"] as $month) {
            $this->assertSame(now('Asia/Dhaka')->format('Y-m'), $this->shown('/accounts?month='.urlencode($month))['month'], $month);
        }
        $this->get(self::AT.'/accounts?month[]=2026-01')->assertOk();
        $karim = $this->person('+8801712000096');
        $this->shop($karim, 'karim-store');
        $this->actingAs($karim);
        $supplier = $this->inShop(fn () => Supplier::query()->value('id'));
        $this->get("/s/karim-store/purchases/$bought->id")->assertNotFound();
        $this->get("/s/karim-store/purchases/suppliers/$supplier")->assertNotFound();
        $this->post("/s/karim-store/purchases/$bought->id/undo", ['why' => 'x'])->assertNotFound();
        $this->post("/s/karim-store/accounts/missing/$this->saree", ['cost' => '5'])->assertNotFound();
        $this->assertSame([], $this->get('/s/karim-store/purchases/goods?q=saree')->json());
        $this->assertSame(10, $this->pieces($this->saree));
    }
}
