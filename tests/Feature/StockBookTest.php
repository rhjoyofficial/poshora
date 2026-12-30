<?php

namespace Tests\Feature;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\Models\Hold;
use App\Modules\Stock\Models\Level;
use App\Modules\Stock\StockBook;
use App\Modules\Stock\StockRefused;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Throwable;

final class StockBookTest extends TestCase
{
    private Shop $mine;

    private StockBook $book;

    private int $me;

    protected function setUp(): void
    {
        parent::setUp();
        $user = $this->person();
        $this->me = $user->id;
        $this->mine = $this->shop($user);
        $this->book = app(StockBook::class);
        app(Tenant::class)->actAs($user->id);
        app(Tenant::class)->enter($this->mine);
    }

    /** @param array<string, mixed> $extra */
    private function variant(array $extra = []): int
    {
        $product = Product::query()->create(['name' => 'Saree']);

        return Variant::query()->create(['product_id' => $product->id, 'price' => 185000, ...$extra])->id;
    }

    /** @phpstan-impure */
    private function level(int $variant): Level
    {
        return Level::query()->findOrFail($variant);
    }

    public function test_a_new_variant_is_not_counted_and_not_in_stock(): void
    {
        $level = $this->level($this->variant());

        $this->assertSame([0, 0, false, null], [$level->on_hand, $level->held, $level->counted, $level->cost()]);
    }

    public function test_the_sum_of_the_moves_is_the_stock(): void
    {
        $id = $this->variant();
        $this->book->move($id, Kind::Opening, 10, 112000);
        $this->book->move($id, Kind::Bought, 5, 124000);
        $this->book->move($id, Kind::Damaged, -1);
        $this->book->move($id, Kind::Returned, 2);
        $last = $this->book->move($id, Kind::Sold, -4);

        $this->assertSame(12, $last->left_after);
        $this->assertSame(12, $this->level($id)->on_hand);
        $this->assertSame(12, (int) DB::table('stock_moves')->where('variant_id', $id)->sum('change'));
        $this->assertTrue($this->level($id)->counted);
    }

    public function test_only_a_purchase_moves_the_average_cost(): void
    {
        $id = $this->variant();
        $this->book->move($id, Kind::Opening, 10, 100000);
        $this->book->move($id, Kind::Bought, 5, 130000);
        $this->assertSame(110000, $this->level($id)->cost());

        $this->book->move($id, Kind::Sold, -8);
        $this->book->move($id, Kind::Returned, 1);
        $this->assertSame(110000, $this->level($id)->cost());

        // A price that was unknown until now, or was typed wrong.
        $this->book->move($id, Kind::Cost, 0, 105000);
        $this->assertSame(105000, $this->level($id)->cost());
        $this->assertSame(8, $this->level($id)->on_hand);
    }

    /** @return array{int, string|null} pieces and the average as the database keeps it */
    private function shelf(int $variant): array
    {
        $row = DB::table('stock_levels')->where('variant_id', $variant)->first(['on_hand', 'unit_cost']);

        return [(int) $row?->on_hand, $row?->unit_cost];
    }

    public function test_transport_shared_over_pieces_loses_nothing(): void
    {
        $id = $this->variant();
        // 7 bags at 270 taka and 100 taka for the van.
        $this->book->move($id, Kind::Bought, 7, totalCost: 7 * 27000 + 10000);
        $this->assertSame([7, '28428.5714'], $this->shelf($id));
        $this->assertSame('28428.5714', $this->book->move($id, Kind::Sold, -3)->worth);

        $this->book->move($id, Kind::Bought, 2, totalCost: 60000);
        $this->assertSame([6, '28952.3809'], $this->shelf($id));
    }

    public function test_a_sale_keeps_the_cost_of_its_own_moment(): void
    {
        $id = $this->variant();
        $this->book->move($id, Kind::Opening, 5, 100000);
        $sold = $this->book->move($id, Kind::Sold, -1);
        $this->book->move($id, Kind::Bought, 4, totalCost: 4 * 200000);
        $later = $this->book->move($id, Kind::Lost, -1);
        $this->book->move($id, Kind::Cost, 0, 90000);

        $this->assertSame(['100000.0000', '150000.0000'], [$sold->refresh()->worth, $later->refresh()->worth]);
    }

    public function test_the_first_known_price_counts_for_what_left_before(): void
    {
        [$id, $other] = [$this->variant(), $this->variant()];
        $this->book->move($id, Kind::Opening, 5);
        $this->book->move($other, Kind::Opening, 5);
        $sold = $this->book->move($id, Kind::Sold, -2);
        $foreign = $this->book->move($other, Kind::Sold, -2);
        $this->assertNull($sold->worth);

        $this->book->move($id, Kind::Cost, 0, 12000);
        $this->book->move($id, Kind::Cost, 0, 15000);
        $this->assertSame(['12000.0000', null], [$sold->refresh()->worth, $foreign->refresh()->worth]);
    }

    public function test_goods_sent_back_leave_at_the_price_they_came_for(): void
    {
        $id = $this->variant(['sell_without_stock' => true]);
        $this->book->move($id, Kind::Opening, 10, 100000);
        $this->book->move($id, Kind::Bought, 10, ref: ['purchase', 1], totalCost: 1200000);
        $this->book->move($id, Kind::SentBack, -10, ref: ['purchase', 1], totalCost: 1200000);
        $this->assertSame([10, '100000.0000'], $this->shelf($id));

        // Never more than is there and free, also where the shop sells before it has.
        $this->book->move($id, Kind::Bought, 10, ref: ['purchase', 2], totalCost: 1000000);
        $this->book->move($id, Kind::Sold, -10);
        $this->book->hold(['order', 1], [$id => 4]);
        try {
            $this->book->move($id, Kind::SentBack, -7, ref: ['purchase', 2], totalCost: 700000);
            $this->fail('Pieces kept for an order went back.');
        } catch (StockRefused $e) {
            $this->assertSame('short', $e->reason);
        }
        // Nor more pieces or more money than came with the purchase.
        $this->refused('PS006', fn () => $this->book->move($id, Kind::SentBack, -1, ref: ['purchase', 1], totalCost: 0));
        $this->refused('PS006', fn () => $this->book->move($id, Kind::SentBack, -1, ref: ['purchase', 2], totalCost: 1000001));
        $this->refused('23514', fn () => $this->book->move($id, Kind::Cost, 0, 5, ref: ['purchase', 2]));
        $this->book->move($id, Kind::SentBack, -6, ref: ['purchase', 2], totalCost: 600000);
        $this->assertSame([4, '100000.0000'], $this->shelf($id));
    }

    public function test_what_was_sold_before_it_was_there_costs_what_came_next(): void
    {
        $id = $this->variant(['sell_without_stock' => true]);
        $this->book->move($id, Kind::Bought, 5, totalCost: 5 * 10000);
        $mixed = $this->book->move($id, Kind::Sold, -10);
        $later = $this->book->move($id, Kind::Sold, -2);
        $this->book->move($id, Kind::Bought, 4, totalCost: 4 * 30000);
        $this->book->move($id, Kind::Bought, 6, totalCost: 6 * 50000);

        // Five of the first, four at 300 and one at 500. The later two at 500.
        $this->assertSame(['22000.0000', '50000.0000'], [$mixed->refresh()->worth, $later->refresh()->worth]);
        $this->assertSame([3, '50000.0000'], $this->shelf($id));
    }

    public function test_the_website_cannot_say_what_a_piece_was_worth(): void
    {
        $id = $this->variant();
        $this->book->move($id, Kind::Opening, 5, 100000);
        DB::table('stock_moves')->insert(['shop_id' => $this->mine->id, 'variant_id' => $id, 'kind' => 'sold', 'change' => -1, 'worth' => 1]);
        $this->assertSame('100000.0000', DB::table('stock_moves')->where('kind', 'sold')->value('worth'));
        $this->expectException(QueryException::class);
        DB::table('stock_moves')->where('kind', 'sold')->update(['worth' => 1]);
    }

    public function test_the_average_starts_again_from_an_empty_shelf(): void
    {
        $id = $this->variant();
        $this->book->move($id, Kind::Opening, 3, 90000);
        $this->book->move($id, Kind::Sold, -3);
        $this->book->move($id, Kind::Bought, 4, 120000);

        $this->assertSame(120000, $this->level($id)->cost());
    }

    public function test_stock_cannot_go_under_zero_unless_the_owner_allows_it(): void
    {
        $id = $this->variant();
        $this->book->move($id, Kind::Opening, 1);

        try {
            $this->book->move($id, Kind::Sold, -2);
            $this->fail('Two were sold from one.');
        } catch (StockRefused $e) {
            $this->assertSame('short', $e->reason);
        }
        $this->assertSame(1, $this->level($id)->on_hand);

        $free = $this->variant(['sell_without_stock' => true]);
        $this->book->move($free, Kind::Sold, -2);
        $this->assertSame(-2, $this->level($free)->on_hand);
    }

    public function test_a_count_is_refused_if_the_book_changed_meanwhile(): void
    {
        $id = $this->variant();
        $this->book->move($id, Kind::Opening, 6);
        $this->book->move($id, Kind::Sold, -1);

        try {
            $this->book->count($id, 6, 5, Kind::Lost);
            $this->fail('The count looked at an old number.');
        } catch (StockRefused $e) {
            $this->assertSame('changed', $e->reason);
        }

        $line = $this->book->count($id, 5, 4, Kind::Damaged);
        $this->assertSame(['damaged', -1, 4], [$line->kind, $line->change, $line->left_after]);

        // More than the book says is a correction, never "damaged".
        $this->assertSame('corrected', $this->book->count($id, 4, 7, Kind::Damaged)->kind);
        $same = $this->book->count($id, 7, 7, Kind::Lost);
        $this->assertSame(['corrected', 0], [$same->kind, $same->change]);
    }

    public function test_a_hold_keeps_all_lines_or_none(): void
    {
        $many = $this->variant();
        $few = $this->variant();
        $this->book->move($many, Kind::Opening, 5);
        $this->book->move($few, Kind::Opening, 1);

        try {
            $this->book->hold(['parcel', 1], [$many => 2, $few => 2]);
            $this->fail('Two were held from one.');
        } catch (StockRefused $e) {
            $this->assertSame($few, $e->variantId);
        }
        $this->assertSame([0, 0], [$this->level($many)->held, $this->level($few)->held]);

        $this->book->hold(['parcel', 2], [$many => 2, $few => 1]);
        $this->assertSame([3, 0], [$this->level($many)->free(), $this->level($few)->free()]);
        $this->expectException(StockRefused::class);
        $this->book->hold(['parcel', 3], [$few => 1]);
    }

    public function test_a_cancelled_order_gives_back_once_and_a_sent_one_sells_once(): void
    {
        $id = $this->variant();
        $this->book->move($id, Kind::Opening, 5);
        $this->book->hold(['parcel', 1], [$id => 2]);
        $this->book->release(['parcel', 1]);
        $this->book->release(['parcel', 1]);
        $this->assertSame([5, 0], [$this->level($id)->on_hand, $this->level($id)->held]);

        $this->book->hold(['parcel', 1], [$id => 3]);
        $this->book->sell(['parcel', 1]);
        $this->book->sell(['parcel', 1]);
        $this->book->release(['parcel', 1]);
        $this->assertSame([2, 0], [$this->level($id)->on_hand, $this->level($id)->held]);
        $this->assertSame(1, DB::table('stock_moves')->where(['kind' => 'sold', 'ref_type' => 'parcel', 'ref_id' => 1])->count());
    }

    public function test_a_direct_sale_cannot_take_what_is_kept_for_an_order(): void
    {
        $id = $this->variant();
        $this->book->move($id, Kind::Opening, 4);
        $this->book->hold(['parcel', 1], [$id => 2]);
        $this->book->move($id, Kind::Sold, -2);

        try {
            $this->book->move($id, Kind::Sold, -1);
            $this->fail('It was kept for the order.');
        } catch (StockRefused $e) {
            $this->assertSame('short', $e->reason);
        }
        // The order itself can still leave, and a broken piece can still be written down.
        $this->book->sell(['parcel', 1]);
        $this->assertSame([0, 0], [$this->level($id)->on_hand, $this->level($id)->held]);
        $this->book->move($id, Kind::Returned, 1);
        $this->book->hold(['parcel', 2], [$id => 1]);
        $this->assertSame(0, $this->book->move($id, Kind::Damaged, -1)->left_after);
    }

    public function test_one_broken_piece_does_not_stop_the_other_orders(): void
    {
        $id = $this->variant();
        $this->book->move($id, Kind::Opening, 10);
        foreach (range(1, 10) as $order) {
            $this->book->hold(['parcel', $order], [$id => 1]);
        }
        $this->book->count($id, 10, 9, Kind::Damaged);

        foreach (range(1, 9) as $order) {
            $this->book->sell(['parcel', $order]);
        }
        $this->assertSame([0, 1], [$this->level($id)->on_hand, $this->level($id)->held]);

        // The piece for the tenth is not there. Its hold stays until somebody decides.
        $this->assertThrows(fn () => $this->book->sell(['parcel', 10]), StockRefused::class);
        $this->assertSame([0, 1], [$this->level($id)->on_hand, $this->level($id)->held]);
    }

    public function test_an_order_sends_only_what_was_kept_for_it(): void
    {
        $id = $this->variant();
        $this->book->move($id, Kind::Opening, 5);
        $this->book->hold(['parcel', 1], [$id => 2]);
        $this->book->hold(['parcel', 2], [$id => 3]);
        $this->book->sell(['parcel', 1]);

        // Its two pieces have left. In its name nothing more can be taken from order 2.
        $this->assertThrows(fn () => $this->book->move($id, Kind::Sold, -1, ref: ['parcel', 1]), StockRefused::class);
        $this->assertThrows(fn () => $this->book->move($id, Kind::Sold, -1, ref: ['parcel', 2]), StockRefused::class);
        $this->book->sell(['parcel', 2]);
        $this->assertSame([0, 0], [$this->level($id)->on_hand, $this->level($id)->held]);
    }

    public function test_an_older_sale_in_the_name_of_an_order_does_not_block_what_is_kept_for_it(): void
    {
        $id = $this->variant();
        $this->book->move($id, Kind::Opening, 5);
        $this->book->move($id, Kind::Sold, -2, ref: ['parcel', 1]);
        $this->book->hold(['parcel', 1], [$id => 2]);
        $this->book->hold(['parcel', 2], [$id => 1]);
        // One piece breaks, so everything on the shelf is kept for somebody.
        $this->book->move($id, Kind::Damaged, -1);
        $this->book->sell(['parcel', 1]);

        $this->assertSame([0, 1], [$this->level($id)->on_hand, $this->level($id)->held]);
    }

    public function test_a_hold_leaves_whole_and_once(): void
    {
        $id = $this->variant();
        $this->book->move($id, Kind::Opening, 9);
        $this->book->hold(['parcel', 1], [$id => 3]);
        $this->book->hold(['parcel', 2], [$id => 6]);
        $other = $this->variant();
        $this->book->move($other, Kind::Opening, 9);
        $hold = Hold::query()->where('ref_id', 1)->sole();
        $sale = fn (array $change) => ['shop_id' => $this->mine->id, 'variant_id' => $id, 'kind' => 'sold', 'change' => -3,
            'ref_type' => 'parcel', 'ref_id' => 1, 'hold_id' => $hold->id, ...$change];

        // Still held, so nothing has left yet.
        $this->refused('PS003', fn () => DB::table('stock_moves')->insert($sale([])));
        Hold::query()->whereKey($hold->id)->update(['state' => 'used']);
        // It cannot be used and forgotten.
        $this->refused('PS003', fn () => DB::statement('set constraints all immediate'));

        foreach ([['change' => -2], ['change' => -4], ['ref_id' => 2], ['ref_type' => null, 'ref_id' => null], ['variant_id' => $other]] as $wrong) {
            $this->refused('PS003', fn () => DB::table('stock_moves')->insert($sale($wrong)));
        }
        $this->refused('23514', fn () => DB::table('stock_moves')->insert($sale(['kind' => 'lost'])));
        DB::table('stock_moves')->insert($sale([]));
        $this->refused('23505', fn () => DB::table('stock_moves')->insert($sale([])));
        DB::statement('set constraints all immediate');
        $this->assertSame([6, 6], [$this->level($id)->on_hand, $this->level($id)->held]);
    }

    /** Random steps against the simplest possible picture of a shelf. */
    public function test_random_work_never_leaves_the_book_wrong(): void
    {
        mt_srand(20270104);
        $ids = [$this->variant(), $this->variant()];
        $shelf = $kept = array_fill_keys($ids, 0);
        $orders = [];
        foreach ($ids as $id) {
            $this->book->move($id, Kind::Opening, 6);
            $shelf[$id] = 6;
        }

        for ($step = 0; $step < 500; $step++) {
            $id = $ids[mt_rand(0, 1)];
            $order = mt_rand(1, 8);
            $many = mt_rand(1, 4);
            $mine = $orders[$order] ?? [];
            $free = $shelf[$id] - $kept[$id];

            [$ok, $work, $after] = match (mt_rand(0, 6)) {
                0 => [true, fn () => $this->book->move($id, Kind::Returned, $many), function () use (&$shelf, $id, $many): void {
                    $shelf[$id] += $many;
                }],
                1 => [$free >= $many, fn () => $this->book->move($id, Kind::Sold, -$many, ref: ['parcel', $order]), function () use (&$shelf, $id, $many): void {
                    $shelf[$id] -= $many;
                }],
                2 => [$shelf[$id] >= $many, fn () => $this->book->move($id, Kind::Lost, -$many), function () use (&$shelf, $id, $many): void {
                    $shelf[$id] -= $many;
                }],
                3, 4 => [$mine === [] && $free >= $many, fn () => $mine === [] ? $this->book->hold(['parcel', $order], [$id => $many]) : throw new StockRefused('short', $id),
                    function () use (&$orders, &$kept, $order, $id, $many): void {
                        $orders[$order] = [$id, $many];
                        $kept[$id] += $many;
                    }],
                5 => [true, fn () => $this->book->release(['parcel', $order]), function () use (&$orders, &$kept, $order, $mine): void {
                    if ($mine !== []) {
                        $kept[$mine[0]] -= $mine[1];
                    }
                    unset($orders[$order]);
                }],
                default => [$mine === [] || $shelf[$mine[0]] >= $mine[1], fn () => $this->book->sell(['parcel', $order]), function () use (&$orders, &$kept, &$shelf, $order, $mine): void {
                    if ($mine !== []) {
                        $kept[$mine[0]] -= $mine[1];
                        $shelf[$mine[0]] -= $mine[1];
                    }
                    unset($orders[$order]);
                }],
            };

            try {
                $work();
                $this->assertTrue($ok, "Step $step was allowed.");
                $after();
            } catch (StockRefused) {
                $this->assertFalse($ok, "Step $step was refused.");
            }
            foreach ($ids as $each) {
                $level = $this->level($each);
                $this->assertSame([$shelf[$each], $kept[$each]], [$level->on_hand, $level->held], "Step $step.");
            }
        }
        DB::statement('set constraints all immediate');
    }

    private function refused(string $code, callable $work): void
    {
        try {
            DB::transaction(fn () => $work());
            $this->fail("It should have been refused with $code.");
        } catch (QueryException $e) {
            $this->assertSame($code, $e->getCode());
        }
    }

    public function test_the_same_order_cannot_hold_twice(): void
    {
        $id = $this->variant();
        $this->book->move($id, Kind::Opening, 5);
        $this->book->hold(['parcel', 1], [$id => 1]);

        $error = rescue(fn () => $this->book->hold(['parcel', 1], [$id => 1]), fn (Throwable $e) => $e, report: false);
        $this->assertInstanceOf(QueryException::class, $error);
        $this->assertSame('23505', $error->getCode());
        $this->assertSame(1, $this->level($id)->held);
    }

    public function test_the_database_writes_who_and_when(): void
    {
        $other = $this->person('+8801712000009', 'Karim');
        $id = $this->variant();
        DB::table('stock_moves')->insert([
            'shop_id' => $this->mine->id, 'variant_id' => $id, 'kind' => 'opening', 'change' => 4,
            'user_id' => $other->id, 'created_at' => '2020-01-01', 'left_after' => 900,
        ]);

        $line = DB::table('stock_moves')->where('variant_id', $id)->sole();
        $this->assertSame($this->me, $line->user_id);
        $this->assertSame(4, $line->left_after);
        $this->assertStringNotContainsString('2020', $line->created_at);
    }

    /** @return array<string, array{string}> */
    public static function forbidden(): array
    {
        return [
            'write the number' => ['update stock_levels set on_hand = 900'],
            'write the cost' => ['update stock_levels set unit_cost = 1'],
            'drop a level' => ['delete from stock_levels'],
            'add a level' => ['insert into stock_levels (variant_id, shop_id, on_hand) select id, shop_id, 9 from variants'],
            'change a line' => ['update stock_moves set change = 900'],
            'drop a line' => ['delete from stock_moves'],
            'empty the book' => ['truncate stock_moves'],
            'change held pieces' => ['update stock_holds set quantity = 1'],
            'drop a hold' => ['delete from stock_holds'],
            'move a variant' => ['update variants set product_id = 1'],
            'drop a variant' => ['delete from variants'],
            'drop a product' => ['delete from products'],
        ];
    }

    #[DataProvider('forbidden')]
    public function test_the_website_cannot_walk_around_the_book(string $sql): void
    {
        $id = $this->variant();
        $this->book->move($id, Kind::Opening, 3);
        $this->book->hold(['parcel', 1], [$id => 2]);

        try {
            DB::transaction(fn () => DB::statement($sql));
            $this->fail("$sql should have been refused.");
        } catch (QueryException $e) {
            $this->assertStringContainsString('permission denied', $e->getMessage());
        }
    }

    public function test_an_ended_hold_cannot_be_opened_again(): void
    {
        $id = $this->variant();
        $this->book->move($id, Kind::Opening, 3);
        $this->book->hold(['parcel', 1], [$id => 2]);
        $this->book->release(['parcel', 1]);

        foreach (['held', 'used', 'released'] as $state) {
            try {
                DB::transaction(fn () => Hold::query()->update(['state' => $state]));
                $this->fail("An ended hold became $state.");
            } catch (QueryException $e) {
                $this->assertSame('PS003', $e->getCode());
            }
        }
        $this->assertSame(0, $this->level($id)->held);
    }

    public function test_another_shops_variant_cannot_be_touched(): void
    {
        $theirs = $this->shop($this->person('+8801712000002', 'Karim'), 'karim-store');
        $id = app(Tenant::class)->run($theirs, function (): int {
            $id = $this->variant();
            $this->book->move($id, Kind::Opening, 5);

            return $id;
        });

        $tries = [
            'move' => fn () => $this->book->move($id, Kind::Sold, -1),
            'hold' => fn () => $this->book->hold(['parcel', 1], [$id => 1]),
            'variant' => fn () => Variant::query()->create(['product_id' => app(Tenant::class)->run($theirs, fn () => Product::query()->firstOrFail()->id), 'price' => 1]),
        ];
        foreach ($tries as $name => $try) {
            try {
                DB::transaction($try);
                $this->fail("$name reached another shop.");
            } catch (QueryException $e) {
                $this->assertSame($name === 'variant' ? '23503' : 'PS404', $e->getCode(), $name);
            }
        }

        $level = app(Tenant::class)->run($theirs, fn () => $this->level($id));
        $this->assertSame([5, 0], [$level->on_hand, $level->held]);
    }
}
