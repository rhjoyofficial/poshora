<?php

namespace Tests\Feature;

use App\Modules\Buying\Actions\Buy;
use App\Modules\Buying\Actions\SendBack;
use App\Modules\Buying\Actions\SupplierMoney;
use App\Modules\Buying\Actions\UndoPurchase;
use App\Modules\Buying\BuyingRefused;
use App\Modules\Buying\Models\Purchase;
use App\Modules\Buying\Models\Supplier;
use App\Modules\Buying\Models\SupplierMove;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Modules\Stock\StockRefused;
use App\Support\Shares;
use App\Support\Tenancy\Tenant;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

final class BuyingTest extends TestCase
{
    private Shop $mine;

    private Supplier $habib;

    private int $saree;

    private int $bag;

    protected function setUp(): void
    {
        parent::setUp();
        $user = $this->person();
        $this->mine = $this->shop($user);
        app(Tenant::class)->actAs($user->id);
        app(Tenant::class)->enter($this->mine);
        $this->habib = Supplier::query()->create(['name' => 'Habib Tant Ghor']);
        [$this->saree, $this->bag] = [$this->sizeOf('Saree'), $this->sizeOf('Bag')];
    }

    private function sizeOf(string $name): int
    {
        $product = Product::query()->create(['name' => $name]);

        return Variant::query()->create(['product_id' => $product->id, 'price' => 185000])->id;
    }

    /**
     * @param  array<int, array{int, int}>  $lines  variant => [pieces, money for all]
     * @param  array{day?: string, supplier_id?: int|null, transport?: int, paid?: int, how?: string|null, bill?: string|null, note?: string|null}  $head
     */
    private function buy(array $lines, array $head = [], ?string $key = null): Purchase
    {
        return app(Buy::class)([
            'day' => '2026-12-01', 'supplier_id' => $this->habib->id, 'transport' => 0, 'paid' => 0, 'how' => 'cash', 'bill' => null, 'note' => null, ...$head,
        ], array_map(fn (array $line) => ['quantity' => $line[0], 'amount' => $line[1]], $lines), $key ?? (string) Str::uuid());
    }

    /** @return array{int, string|null} */
    private function shelf(int $variant): array
    {
        $row = DB::table('stock_levels')->where('variant_id', $variant)->first(['on_hand', 'unit_cost']);

        return [(int) $row?->on_hand, $row?->unit_cost];
    }

    /** @phpstan-impure */
    private function due(): int
    {
        return $this->habib->refresh()->due;
    }

    private function refused(string $reason, Closure $work): void
    {
        try {
            $work();
        } catch (BuyingRefused $e) {
            $this->assertSame($reason, $e->reason);

            return;
        }
        $this->fail("Nothing was refused, expected '$reason'.");
    }

    public function test_goods_cost_and_due_move_together(): void
    {
        $bought = $this->buy([$this->saree => [10, 1120000], $this->bag => [7, 189000]], ['transport' => 10000, 'paid' => 500000, 'how' => 'bkash']);

        // The van is shared by value: 8,556 and 1,443, and the poisha that is left goes to the larger one.
        $this->assertSame([8557, 1443], $bought->lines->pluck('share')->all());
        $this->assertSame([10, '112855.7000'], $this->shelf($this->saree));
        $this->assertSame([7, '27206.1429'], $this->shelf($this->bag));
        $this->assertSame(1319000 - 500000, $this->due());
        $this->assertSame(['purchase', 'payment'], SupplierMove::query()->orderBy('id')->pluck('kind')->all());
        $this->assertSame([1319000, 819000], SupplierMove::query()->orderBy('id')->pluck('due_after')->all());
    }

    public function test_the_same_form_twice_is_one_purchase(): void
    {
        $key = (string) Str::uuid();
        $first = $this->buy([$this->saree => [10, 1120000]], key: $key);

        $this->assertSame($first->id, $this->buy([$this->saree => [10, 1120000]], key: $key)->id);
        $this->assertSame(10, $this->shelf($this->saree)[0]);
        $this->assertSame(1120000, $this->due());
    }

    public function test_the_market_is_paid_at_once_and_nobody_pays_more_than_the_bill(): void
    {
        $this->refused('paid', fn () => $this->buy([$this->saree => [1, 100000]], ['supplier_id' => null, 'paid' => 99999]));
        $this->refused('paid', fn () => $this->buy([$this->saree => [1, 100000]], ['paid' => 100001]));
        $this->assertSame([0, null], $this->shelf($this->saree));

        $this->buy([$this->saree => [1, 100000]], ['supplier_id' => null, 'paid' => 100000]);
        $this->assertSame(0, SupplierMove::query()->count());
    }

    public function test_a_wrong_purchase_is_undone_with_its_payment(): void
    {
        $this->buy([$this->saree => [10, 1000000]]);
        $wrong = $this->buy([$this->saree => [10, 1200000], $this->bag => [7, 189000]], ['transport' => 10001, 'paid' => 5000]);

        app(UndoPurchase::class)($wrong->id, 'Typed twice');

        $this->assertSame([10, '100000.0000'], $this->shelf($this->saree));
        $this->assertSame(0, $this->shelf($this->bag)[0]);
        $this->assertSame(1000000, $this->due());
        $this->refused('undone', fn () => app(UndoPurchase::class)($wrong->id, 'Again'));
        $this->assertSame(1, DB::table('audit_entries')->where('action', 'purchase.undone')->count());
    }

    public function test_goods_that_are_sold_cannot_be_undone(): void
    {
        $bought = $this->buy([$this->bag => [7, 189000], $this->saree => [10, 1120000]]);
        app(StockBook::class)->move($this->bag, Kind::Sold, -1);

        $this->refused('short', fn () => app(UndoPurchase::class)($bought->id, 'Wrong'));
        // All or nothing: the sarees did not go either.
        $this->assertSame([10, '112000.0000'], $this->shelf($this->saree));
        $this->assertSame(1309000, $this->due());
        $this->assertNull($bought->refresh()->undone_at);
    }

    public function test_some_go_back_and_all_of_them_are_exactly_the_bill(): void
    {
        // 7 for 1,000 taka: no whole price for one.
        $bought = $this->buy([$this->bag => [7, 100000]], ['transport' => 700]);
        $back = app(SendBack::class);

        $back($bought->id, [$this->bag => 3], 0, '2026-12-05');
        $this->assertSame(700 + 100000 - 42857, $this->due());
        $this->refused('changed', fn () => $back($bought->id, [$this->bag => 3], 0, '2026-12-05'));
        $this->refused('pieces', fn () => $back($bought->id, [$this->bag => 5], 3, '2026-12-05'));
        $this->refused('pieces', fn () => $back($bought->id, [$this->saree => 1], 3, '2026-12-05'));
        $this->refused('part', fn () => app(UndoPurchase::class)($bought->id, 'Wrong'));

        $back($bought->id, [$this->bag => 4], 3, '2026-12-06');
        $this->assertSame(700, $this->due());
        $this->assertSame(0, $this->shelf($this->bag)[0]);
    }

    private function sold(int $pieces, ?int $variant = null): int
    {
        return (int) app(StockBook::class)->move($variant ?? $this->saree, Kind::Sold, -$pieces)->id;
    }

    /** What all the pieces that left were worth, in poisha. Null when one of them is not known. */
    private function charged(int $variant): ?float
    {
        $rows = DB::table('stock_moves')->where('variant_id', $variant)->whereIn('kind', ['sold', 'damaged', 'lost'])->get(['change', 'worth']);

        return $rows->contains(fn (object $row) => $row->worth === null) ? null : (float) $rows->sum(fn (object $row) => -$row->change * (float) $row->worth);
    }

    public function test_an_undone_purchase_takes_back_the_prices_it_gave(): void
    {
        app(StockBook::class)->move($this->saree, Kind::Opening, 5);
        $this->sold(1);
        $wrong = $this->buy([$this->saree => [10, 1000]]);
        $this->assertSame(100.0, $this->charged($this->saree));
        app(UndoPurchase::class)($wrong->id, 'Typed wrong');
        $this->assertNull($this->charged($this->saree));
        $this->assertSame([4, null], $this->shelf($this->saree));

        $this->buy([$this->saree => [10, 1000000]]);
        $this->assertSame(100000.0, $this->charged($this->saree));
        $this->assertSame([14, '100000.0000'], $this->shelf($this->saree));
    }

    public function test_what_was_sold_beside_a_wrong_purchase_costs_what_was_really_paid(): void
    {
        $this->buy([$this->saree => [10, 100000]]);
        $wrong = $this->buy([$this->saree => [10, 1000000]]);
        $this->sold(5);
        $this->assertSame(275000.0, $this->charged($this->saree));
        app(UndoPurchase::class)($wrong->id, 'Typed wrong');
        $this->sold(5);
        $this->assertSame(100000.0, $this->charged($this->saree));
    }

    public function test_the_transport_of_goods_that_go_back_is_a_cost(): void
    {
        $bought = $this->buy([$this->saree => [10, 100000]], ['transport' => 50001]);
        $lost = fn () => (int) DB::table('cost_entries')->where('kind', 'other')->sum('amount');
        app(SendBack::class)($bought->id, [$this->saree => 3], 0, '2026-12-05');
        $this->assertSame([15000, '15000.1429'], [$lost(), $this->shelf($this->saree)[1]]);
        app(SendBack::class)($bought->id, [$this->saree => 7], 3, '2026-12-06');
        $this->assertSame([50001, 50001], [$lost(), $this->due()]);
        $this->refused('early', fn () => app(SendBack::class)($bought->id, [$this->saree => 1], 10, '2026-11-30'));
    }

    /** Whatever happens, in any order: what the shop paid is in what left, in what is still there, or in the lost transport. */
    public function test_no_money_is_made_or_lost_between_the_purchases_and_the_sales(): void
    {
        foreach (range(1, 12) as $round) {
            $size = $this->sizeOf("Size $round");
            $all = [$this->buy([$size => [40, random_int(1000, 900000)]], ['transport' => random_int(0, 9999)])];
            foreach (range(1, 25) as $step) {
                $one = $all[array_rand($all)];
                try {
                    match (random_int(1, 6)) {
                        1, 2 => $all[] = $this->buy([$size => [random_int(1, 20), random_int(1, 2000000)]], ['transport' => random_int(0, 9999)]),
                        3, 4 => $this->sold(random_int(1, 6), $size),
                        5 => app(SendBack::class)($one->id, [$size => random_int(1, 5)], (int) DB::table('stock_moves')->where(['kind' => 'sent_back', 'ref_id' => $one->id])->sum(DB::raw('-change')), '2026-12-05'),
                        6 => app(UndoPurchase::class)($one->id, 'x'),
                    };
                } catch (BuyingRefused|StockRefused) {
                    // Not that many are there.
                }
            }
            $moves = DB::table('stock_moves')->where('variant_id', $size);
            $paid = (int) (clone $moves)->where('kind', 'bought')->sum('total_cost') - (int) (clone $moves)->where('kind', 'sent_back')->sum('total_cost');
            [$left, $worth] = $this->shelf($size);
            // Four places after the poisha, a few hundred pieces: the rest is rounding.
            $this->assertEqualsWithDelta($paid, (float) $this->charged($size) + $left * (float) $worth, 5, "Round $round");
        }
    }

    public function test_a_form_that_was_put_right_does_not_vanish(): void
    {
        $key = (string) Str::uuid();
        $this->buy([$this->saree => [10, 100000]], key: $key);
        $this->refused('twice', fn () => $this->buy([$this->saree => [10, 900000]], key: $key));
        $this->refused('twice', fn () => $this->buy([$this->saree => [10, 100000]], ['bill' => 'B-1'], $key));

        $money = app(SupplierMoney::class);
        $money($this->habib, 'payment', -5000, '2026-12-02', 'bkash', null, $key);
        $this->refused('twice', fn () => $money($this->habib, 'payment', -50000, '2026-12-02', 'bkash', null, $key));
        $this->assertSame(95000, $this->due());
    }

    public function test_payments_opening_and_corrections_make_the_due(): void
    {
        $money = app(SupplierMoney::class);
        $key = (string) Str::uuid();
        $money($this->habib, 'opening', 250000, '2026-12-01', null, null, (string) Str::uuid());
        $money($this->habib, 'payment', -300000, '2026-12-02', 'bkash', 'TrxID 9A', $key);
        $money($this->habib, 'payment', -300000, '2026-12-02', 'bkash', 'TrxID 9A', $key);
        $this->assertSame(-50000, $this->due());

        $money($this->habib, 'corrected', 50000, '2026-12-03', null, 'The bill was read wrong', (string) Str::uuid());
        $this->assertSame(0, $this->due());
        $this->assertSame(0, (int) SupplierMove::query()->sum('amount'));
    }

    public function test_the_books_cannot_be_rewritten(): void
    {
        $bought = $this->buy([$this->saree => [2, 200000]], ['paid' => 1]);

        foreach ([
            fn () => DB::table('suppliers')->update(['due' => 0]),
            fn () => DB::table('purchases')->update(['goods' => 1]),
            fn () => DB::table('purchase_lines')->update(['amount' => 1]),
            fn () => DB::table('supplier_moves')->update(['amount' => 1]),
            fn () => DB::table('supplier_moves')->delete(),
            fn () => DB::table('purchases')->where('id', $bought->id)->delete(),
            fn () => DB::table('order_costs')->delete(),
            // A head whose lines say something else, seen at the end of the step.
            function (): void {
                $shop = $this->mine->id;
                DB::table('purchases')->insert(['shop_id' => $shop, 'once_key' => Str::uuid(), 'day' => '2026-12-01', 'goods' => 5, 'paid' => 5, 'how' => 'cash']);
                DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
            },
        ] as $i => $attack) {
            try {
                DB::transaction($attack);
                $this->fail("Attack $i went through.");
            } catch (QueryException $e) {
                $this->assertContains($e->getCode(), ['42501', 'PS009'], "Attack $i");
            }
        }
        $this->assertSame(199999, $this->due());
    }

    public function test_another_shop_cannot_be_reached(): void
    {
        $bought = $this->buy([$this->saree => [2, 200000]]);
        $other = $this->person('+8801712000009', 'Rina');
        app(Tenant::class)->actAs($other->id);
        app(Tenant::class)->enter($this->shop($other, 'other'));
        $own = $this->sizeOf('Own');

        foreach ([
            fn () => $this->buy([$own => [1, 1]]),
            fn () => $this->buy([$this->saree => [1, 1]], ['supplier_id' => null, 'paid' => 1]),
            fn () => app(UndoPurchase::class)($bought->id, 'x'),
            fn () => app(SendBack::class)($bought->id, [$this->saree => 1], 0, '2026-12-01'),
        ] as $i => $attack) {
            try {
                $attack();
                $this->fail("Attack $i went through.");
            } catch (ModelNotFoundException) {
                $this->assertSame(0, Purchase::query()->count());
            }
        }
    }

    public function test_shares_always_add_up(): void
    {
        $this->assertSame([], Shares::of(5, []));
        $this->assertSame([2, 1, 1], Shares::of(4, [0, 0, 0]));
        $this->assertSame(['a' => 34, 'b' => 33, 'c' => 33], Shares::of(100, ['a' => 1, 'b' => 1, 'c' => 1]));
        // Larger than an integer can multiply.
        $this->assertSame([75_000_000_000, 25_000_000_000], Shares::of(100_000_000_000, [90_000_000_000, 30_000_000_000]));
        foreach (range(1, 200) as $i) {
            $weights = array_map(fn () => random_int(0, 10 ** random_int(1, 11)), range(1, random_int(1, 9)));
            $whole = random_int(0, 100_000_000_000);
            $parts = Shares::of($whole, $weights);
            $this->assertSame($whole, array_sum($parts));
            $this->assertSame([], array_filter($parts, fn (int $part) => $part < 0));
        }
    }
}
