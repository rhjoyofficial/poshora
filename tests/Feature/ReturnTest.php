<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Buying\Actions\Buy;
use App\Modules\Buying\Actions\UndoPurchase;
use App\Modules\Buying\BuyingRefused;
use App\Modules\Buying\Models\Purchase;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Actions\WriteOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\OrderRefused;
use App\Modules\Orders\StaffOrder;
use App\Modules\Profit\Khata;
use App\Modules\Profit\Models\OrderCost;
use App\Modules\Profit\Period;
use App\Modules\Returns\Actions\CheckReturn;
use App\Modules\Returns\Models\ReturnCheck;
use App\Modules\Returns\ReturnRefused;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\Models\Level;
use App\Modules\Stock\StockBook;
use App\Support\Tenancy\Tenant;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

final class ReturnTest extends TestCase
{
    private User $owner;

    private Shop $shop;

    private int $saree;

    private int $mug;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->person();
        $this->shop = $this->shop($this->owner);
        app(Tenant::class)->actAs($this->owner->id);
        app(Tenant::class)->enter($this->shop);
        $this->saree = $this->thing('Saree', 185000);
        $this->mug = $this->thing('Mug', 40000);
        $this->bought($this->saree, 10, 1200000);
        $this->bought($this->mug, 10, 200000);
    }

    private function thing(string $name, int $price): int
    {
        $product = Product::query()->create(['name' => $name, 'status' => 'live']);

        return Variant::query()->create(['product_id' => $product->id, 'price' => $price])->id;
    }

    private function bought(int $variant, int $pieces, int $amount): int
    {
        return app(Buy::class)(
            ['day' => now('Asia/Dhaka')->toDateString(), 'supplier_id' => null, 'transport' => 0, 'paid' => $amount, 'how' => 'cash', 'bill' => null, 'note' => null],
            [$variant => ['quantity' => $pieces, 'amount' => $amount]], (string) Str::uuid(),
        )->id;
    }

    private function sent(int $sarees = 3, int $mugs = 1): Order
    {
        $order = app(WriteOrder::class)->take(
            new StaffOrder(new Buyer('Labonee', '+8801819336200', 'House 14', 'dhaka'), Basket::of(array_filter([$this->saree => $sarees, $this->mug => $mugs])), 7000, 0, 7000 + 185000 * $sarees + 40000 * $mugs),
            'hand', (string) Str::uuid(),
        );

        return $this->go($order, OrderState::Confirmed, OrderState::Packed, OrderState::Sent);
    }

    private function go(Order $order, OrderState ...$steps): Order
    {
        foreach ($steps as $to) {
            $order = app(MoveOrder::class)($order->id, $to, $order->version, true);
        }

        return $order;
    }

    /** @return array{good: int, damaged: int, missing: int, wrong: int} */
    private function said(int $good = 0, int $damaged = 0, int $missing = 0, int $wrong = 0): array
    {
        return ['good' => $good, 'damaged' => $damaged, 'missing' => $missing, 'wrong' => $wrong];
    }

    private function free(int $variant): int
    {
        return Level::query()->findOrFail($variant)->on_hand;
    }

    private function left(): int
    {
        return $this->khata()['left'];
    }

    /** @return array<string, mixed> */
    private function khata(): array
    {
        $month = Period::month(now('Asia/Dhaka')->format('Y-m'));
        $this->assertNotNull($month);

        return app(Khata::class)->of($month);
    }

    /** What the shelf is worth, in poisha. Money that leaves it has to be seen in the month, and the other way round. */
    private function shelf(): float
    {
        return (float) Level::query()->toBase()->selectRaw('sum(on_hand * unit_cost) as worth')->value('worth');
    }

    public function test_good_pieces_are_sold_again_and_the_others_are_a_loss_of_the_month(): void
    {
        $order = $this->go($this->sent(), OrderState::Returned);
        OrderCost::query()->create(['order_id' => $order->id, 'source' => 'person', 'amount' => 11000]);
        $this->assertSame([7, 9], [$this->free($this->saree), $this->free($this->mug)]);
        $this->assertSame(-11000, $this->left());
        $this->assertSame(['orders' => 1, 'worth' => 380000], $this->khata()['unchecked']);

        app(CheckReturn::class)($order->id, [$this->saree => $this->said(1, 1, 1), $this->mug => $this->said(wrong: 1)], 'Wet box');

        // 1 of 3 sarees back; the lost ones are 120,000 each and the mug 20,000.
        $this->assertSame([8, 9], [$this->free($this->saree), $this->free($this->mug)]);
        $khata = $this->khata();
        $this->assertSame([260000, 11000, -271000], [$khata['damaged'], $khata['refused'], $khata['left']]);
        $this->assertSame(['orders' => 0, 'worth' => 0], $khata['unchecked']);
        // 1,400,000 was bought. What is not on the shelf any more is exactly the loss.
        $this->assertSame(1400000.0 - 260000, $this->shelf());
        $this->assertSame('checked_bad', $order->events()->reorder()->orderByDesc('id')->first()?->kind);
    }

    public function test_a_delivered_order_that_comes_back_leaves_only_the_courier_when_all_is_good(): void
    {
        $order = $this->go($this->sent(), OrderState::Delivered, OrderState::Returned);
        OrderCost::query()->create(['order_id' => $order->id, 'source' => 'person', 'amount' => 11000]);
        app(CheckReturn::class)($order->id, [$this->saree => $this->said(3), $this->mug => $this->said(1)]);

        $this->assertSame([10, 10], [$this->free($this->saree), $this->free($this->mug)]);
        $this->assertSame(-11000, $this->left());
        $this->assertSame(1400000.0, $this->shelf());
    }

    public function test_pieces_come_back_at_the_worth_they_left_with(): void
    {
        $order = $this->go($this->sent(), OrderState::Returned);
        // Bought dearer in between: 7 of 1,200 and 7 of 1,600 are 1,400 each.
        $this->bought($this->saree, 7, 1120000);
        app(CheckReturn::class)($order->id, [$this->saree => $this->said(3), $this->mug => $this->said(1)]);

        // Nothing was lost, so the shelf holds all that was ever paid.
        $this->assertEqualsWithDelta(1400000 + 1120000, $this->shelf(), 1);
        $this->assertSame(17, $this->free($this->saree));
    }

    public function test_a_wrong_purchase_that_is_undone_changes_what_came_back_too(): void
    {
        $wrong = Purchase::query()->findOrFail($this->bought($this->saree, 10, 10000000));
        $order = $this->go($this->sent(), OrderState::Returned);
        app(CheckReturn::class)($order->id, [$this->saree => $this->said(2, 1), $this->mug => $this->said(1)]);
        app(UndoPurchase::class)($wrong->id, 'Typed wrong');

        // One saree of 1,200 is broken. The rest of what was really paid lies on the shelf.
        $this->assertSame([9, 120000], [$this->free($this->saree), $this->khata()['damaged']]);
        $this->assertSame(1400000.0 - 120000, $this->shelf());
    }

    public function test_what_came_back_before_any_price_was_known_gets_the_first_price_too(): void
    {
        // Sold and back from stock whose price nobody ever wrote down.
        $lamp = $this->thing('Lamp', 185000);
        app(StockBook::class)->move($lamp, Kind::Opening, 10);
        // Sold and back from a purchase that turns out never to have been.
        $bowl = $this->thing('Bowl', 185000);
        $wrong = $this->bought($bowl, 10, 999000);

        foreach ([$lamp, $bowl] as $id) {
            $this->saree = $id;
            $order = $this->go($this->sent(3, 0), OrderState::Returned);
            app(CheckReturn::class)($order->id, [$id => $this->said(2, 1)]);
            $this->bought($id, 10, 500000);
            if ($id === $bowl) {
                app(UndoPurchase::class)($wrong, 'Typed wrong');
            }
            $rows = DB::table('stock_moves')->where('variant_id', $id)->whereIn('kind', ['sold', 'returned', 'damaged'])->orderBy('id')->get();
            $this->assertSame([50000.0, 50000.0, 50000.0], $rows->map(fn (object $row) => (float) $row->worth)->all());
            $this->assertSame(150000, $rows->firstWhere('kind', 'returned')?->total_cost);
        }
        // Of the bowls 10 were really bought and one is broken.
        $this->assertSame([9, 50000.0], [$this->free($bowl), (float) Level::query()->findOrFail($bowl)->unit_cost]);
    }

    public function test_a_price_nobody_knows_stays_unknown_when_more_comes_back_than_was_there(): void
    {
        $cap = $this->thing('Cap', 185000);
        Variant::query()->whereKey($cap)->update(['sell_without_stock' => true]);
        $this->saree = $cap;
        app(StockBook::class)->move($cap, Kind::Opening, 2);
        $this->sent(1, 0);
        $order = $this->go($this->sent(3, 0), OrderState::Returned);
        app(CheckReturn::class)($order->id, [$cap => $this->said(3, 0)]);
        $this->assertSame([1, null], [$this->free($cap), Level::query()->findOrFail($cap)->unit_cost]);
        $this->assertSame(0, DB::table('stock_moves')->where('variant_id', $cap)->where(fn ($query) => $query->whereNotNull('worth')->orWhereNotNull('total_cost'))->count());

        $this->bought($cap, 1, 60000);
        $rows = DB::table('stock_moves')->where('variant_id', $cap)->whereIn('kind', ['sold', 'returned'])->orderBy('id')->get();
        $this->assertSame([60000.0, 60000.0, 60000.0], $rows->map(fn (object $row) => (float) $row->worth)->all());
        $this->assertSame([180000, 60000.0], [$rows->firstWhere('kind', 'returned')?->total_cost, (float) Level::query()->findOrFail($cap)->unit_cost]);
    }

    /** Sold before it was there, and back again: the sale's worth stands before the goods fill anything else. */
    public function test_pieces_that_come_back_first_fill_their_own_sale(): void
    {
        $cap = $this->thing('Cap', 185000);
        Variant::query()->whereKey($cap)->update(['sell_without_stock' => true]);
        $this->saree = $cap;
        app(StockBook::class)->move($cap, Kind::Opening, 5, 3601);
        $back = function (Order $order, int $good, int $bad = 0) use ($cap): void {
            app(CheckReturn::class)($this->go($order, OrderState::Returned)->id, [$cap => $this->said($good, $bad)]);
        };
        $this->sent(5, 0);
        $a = $this->sent(1, 0);
        $this->bought($cap, 2, 20294);
        $this->bought($cap, 2, 3263);
        $b = $this->sent(1, 0);
        $this->sent(3, 0);
        $c = $this->sent(4, 0);
        $back($b, 1);
        $back($a, 1);
        $this->bought($cap, 1, 10055);
        $back($c, 2, 2);

        $rows = DB::table('stock_moves')->where('variant_id', $cap)->get();
        foreach ([$a, $b, $c] as $order) {
            $sold = $rows->where('ref_id', $order->id)->where('kind', 'sold')->sum(fn (object $row) => -$row->change * (float) $row->worth);
            $this->assertEqualsWithDelta($sold, $rows->where('ref_id', $order->id)->where('kind', 'returned')->sum('total_cost'), 1);
        }
        $in = 5 * 3601 + $rows->whereIn('kind', ['bought', 'returned'])->sum('total_cost');
        $gone = $rows->whereIn('kind', ['sold', 'damaged', 'lost'])->sum(fn (object $row) => -$row->change * (float) $row->worth);
        $shelf = Level::query()->findOrFail($cap);
        $this->assertSame(0, $shelf->on_hand);
        $this->assertEqualsWithDelta($in, $gone, 3);
    }

    /** Sales, returns, purchases and undone purchases in any order: what was paid is on the shelf, with a buyer, or lost. */
    public function test_no_money_is_made_or_lost_when_parcels_come_back(): void
    {
        foreach (range(1, 8) as $round) {
            $this->saree = $this->thing("Saree $round", 185000);
            // Half of them may be sold before they are there.
            Variant::query()->whereKey($this->saree)->update(['sell_without_stock' => $round > 4]);
            $all = [$this->bought($this->saree, 40, random_int(1000, 9000000))];
            $away = [];
            foreach (range(1, 22) as $step) {
                try {
                    match (random_int(1, 6)) {
                        1 => $all[] = $this->bought($this->saree, random_int(1, 20), random_int(1, 5000000)),
                        2, 3 => $away[] = $this->sent(random_int(1, 5), 0),
                        4, 5 => ($order = array_pop($away)) === null ?: app(CheckReturn::class)($this->go($order, OrderState::Returned)->id, [$this->saree => $this->said($order->pieces()[$this->saree] - 1, 1)]),
                        6 => app(UndoPurchase::class)($all[array_rand($all)], 'x'),
                    };
                } catch (BuyingRefused|OrderRefused) {
                    // Not that many are there.
                }
            }
            $rows = DB::table('stock_moves')->where('variant_id', $this->saree)->get(['kind', 'change', 'worth', 'total_cost']);
            $paid = $rows->where('kind', 'bought')->sum('total_cost') - $rows->where('kind', 'sent_back')->sum('total_cost') + $rows->where('kind', 'returned')->sum('total_cost');
            $gone = $rows->whereIn('kind', ['sold', 'damaged', 'lost'])->sum(fn (object $row) => -$row->change * (float) $row->worth);
            $shelf = Level::query()->findOrFail($this->saree);
            if ($shelf->on_hand < 0) {
                // What is sold and not there yet has only a guess for its price.
                continue;
            }
            $this->assertEqualsWithDelta($paid, $gone + $shelf->on_hand * (float) $shelf->unit_cost, 10, "Round $round");
        }
    }

    public function test_it_is_looked_at_once_and_every_piece_has_an_answer(): void
    {
        $order = $this->sent();
        $all = [$this->saree => $this->said(3), $this->mug => $this->said(1)];
        $this->refused('step', $order, $all);
        $order = $this->go($order, OrderState::Returned);
        $this->refused('pieces', $order, [$this->saree => $this->said(3)]);
        $this->refused('pieces', $order, [$this->saree => $this->said(2), $this->mug => $this->said(1)]);
        $this->refused('pieces', $order, [$this->saree => $this->said(4, -1), $this->mug => $this->said(1)]);
        $this->refused('pieces', $order, [...[$this->thing('Other', 100) => $this->said(1)], ...$all]);
        $this->assertSame([7, 9], [$this->free($this->saree), $this->free($this->mug)]);

        app(CheckReturn::class)($order->id, $all);
        $this->refused('done', $order, $all);
        $this->assertSame([10, 10], [$this->free($this->saree), $this->free($this->mug)]);

        // The goods are on the shelf, so the parcel can not be on its way again.
        try {
            $this->go($order->refresh(), OrderState::Sent);
            $this->fail('It went back to the courier');
        } catch (OrderRefused $e) {
            $this->assertSame('checked', $e->reason);
        }
    }

    /** @param array<int, array{good: int, damaged: int, missing: int, wrong: int}> $found */
    private function refused(string $why, Order $order, array $found): void
    {
        try {
            app(CheckReturn::class)($order->id, $found);
            $this->fail("Not refused: $why");
        } catch (ReturnRefused $e) {
            $this->assertSame($why, $e->reason);
        }
    }

    public function test_the_database_keeps_the_rule_too(): void
    {
        $order = $this->sent();
        $line = ['order_id' => $order->id, 'variant_id' => $this->saree, ...$this->said(3)];
        $no = function (Closure $try): void {
            try {
                DB::transaction(function () use ($try): void {
                    $try();
                });
                $this->fail('The database said yes');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        };
        $no(fn () => ReturnCheck::query()->create($line));
        $this->go($order, OrderState::Returned);
        $no(fn () => ReturnCheck::query()->create([...$line, 'good' => 2]));
        $kept = ReturnCheck::query()->create($line);
        $no(fn () => ReturnCheck::query()->create($line));
        $no(fn () => $kept->update(['good' => 0]));
        $no(fn () => $kept->delete());
    }

    public function test_the_person_who_packs_looks_and_never_sees_a_cost(): void
    {
        $order = $this->go($this->sent(1), OrderState::Returned);
        $packer = $this->person('+8801712000002', 'Rahim');
        $this->seat($this->shop, $packer, Role::Packer);
        $base = '/s/rongdhonu/returns';

        $page = $this->actingAs($packer)->get("$base/$order->id")->assertOk();
        $page->assertInertia(fn (AssertableInertia $at) => $at->component('returns/one')->missing('order.money')->missing('order.lines.0.worth')->where('order.opens', false));
        $this->assertSame(['id', 'name', 'label', 'pieces', 'photo', 'found'], array_keys($page->inertiaProps('order')['lines'][0]));
        $this->actingAs($this->owner)->get("$base/$order->id")->assertInertia(fn (AssertableInertia $at) => $at->where('order.lines.0.worth', 120000)->where('order.money.charge', null));

        $this->actingAs($packer)->get($base)->assertInertia(fn (AssertableInertia $at) => $at->where('waiting', 1)->where('rows.0.number', $order->number));
        $this->actingAs($packer)->post("$base/$order->id", ['found' => [$this->saree => $this->said(1)]])->assertSessionHasErrors('found');
        $this->actingAs($packer)->post("$base/$order->id", ['found' => [$this->saree => $this->said(1), $this->mug => $this->said(0, 1)]])->assertSessionHasNoErrors()->assertRedirect($base);
        $this->actingAs($packer)->get($base)->assertInertia(fn (AssertableInertia $at) => $at->where('waiting', 0)->has('rows', 0));
        $this->actingAs($packer)->get("$base?tab=done")->assertInertia(fn (AssertableInertia $at) => $at->where('rows.0.bad', 1));

        // Not for the person who does the accounts, and not for another shop.
        $books = $this->person('+8801712000003', 'Karim');
        $this->seat($this->shop, $books, Role::Accounts);
        $this->actingAs($books)->get($base)->assertForbidden();
        $other = $this->person('+8801712000004', 'Mitu');
        $this->shop($other, 'other');
        $this->actingAs($other)->get("/s/other/returns/$order->id")->assertNotFound();
        $this->actingAs($other)->post("/s/other/returns/$order->id", ['found' => [$this->saree => $this->said(1)]])->assertNotFound();
    }
}
