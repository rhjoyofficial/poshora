<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Catalogue\Models\Category;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Actions\CloseSheet;
use App\Modules\Stock\Actions\OpenSheet;
use App\Modules\Stock\Actions\WriteCounts;
use App\Modules\Stock\Codes;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\Models\Level;
use App\Modules\Stock\Models\Move;
use App\Modules\Stock\Models\Sheet;
use App\Modules\Stock\Models\SheetCount;
use App\Modules\Stock\SheetRefused;
use App\Modules\Stock\SheetSums;
use App\Modules\Stock\StockBook;
use App\Modules\Stock\StockRefused;
use App\Support\Tenancy\Tenant;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Many hands count one shelf. */
final class SheetTest extends TestCase
{
    private const A = '11111111-1111-4111-8111-111111111111';

    private const B = '22222222-2222-4222-8222-222222222222';

    private User $owner;

    private Shop $shop;

    private int $saree;

    private int $mug;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->person();
        $this->shop = $this->shop($this->owner);
        $this->enter();
        $this->saree = $this->thing('Saree', 10);
        $this->mug = $this->thing('Mug', 5);
    }

    private function enter(): void
    {
        app(Tenant::class)->actAs($this->owner->id);
        app(Tenant::class)->enter($this->shop);
    }

    private function thing(string $name, ?int $pieces, ?int $category = null): int
    {
        $id = Variant::query()->create(['product_id' => Product::query()->create(['name' => $name, 'status' => 'live', 'category_id' => $category])->id, 'price' => 50000])->id;
        if ($pieces !== null) {
            app(StockBook::class)->move($id, Kind::Opening, $pieces, 20000);
        }

        return $id;
    }

    private function sheet(?int $category = null): Sheet
    {
        return app(OpenSheet::class)($category, $this->owner->id);
    }

    /** @param array<int, int> $found */
    private function counts(Sheet $sheet, array $found, string $hand = self::A): void
    {
        app(WriteCounts::class)($sheet, $hand, $found);
    }

    private function close(Sheet $sheet, Kind $why = Kind::Lost): int
    {
        return app(CloseSheet::class)($sheet->id, $why, SheetSums::sign(SheetSums::of($sheet)));
    }

    private function here(int $variant): int
    {
        return Level::query()->findOrFail($variant)->on_hand;
    }

    /** @param Closure(): mixed $work */
    private function refused(Closure $work): ?string
    {
        try {
            DB::transaction($work);
        } catch (SheetRefused|StockRefused $e) {
            return $e->reason;
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }

        return null;
    }

    public function test_two_hands_count_together_and_a_message_that_comes_twice_counts_once(): void
    {
        $new = $this->thing('New', null);
        $sheet = $this->sheet();
        $this->counts($sheet, [$this->saree => 3, $this->mug => 5]);
        $this->counts($sheet, [$this->saree => 4, $this->mug => 5]);
        $this->counts($sheet, [$this->saree => 4, $this->mug => 5]);
        $this->counts($sheet, [$this->saree => 5, $new => 2], self::B);
        $this->assertSame([10, 5], [$this->here($this->saree), $this->here($this->mug)]);

        $this->assertSame(2, $this->close($sheet));
        $this->assertSame([9, 5, 2], [$this->here($this->saree), $this->here($this->mug), $this->here($new)]);
        $this->assertSame(
            [[$this->saree, 'lost', -1], [$this->mug, 'corrected', 0], [$new, 'opening', 2]],
            Move::query()->where('ref_type', 'sheet')->orderBy('variant_id')->get()->map(fn (Move $move) => [$move->variant_id, $move->kind, $move->change])->all(),
        );
        $this->assertTrue(Level::query()->findOrFail($new)->counted);
        $this->assertSame('ended', $this->refused(fn () => $this->close($sheet)));
        $this->assertSame('ended', $this->refused(fn () => $this->counts($sheet, [$this->saree => 1])));
    }

    public function test_what_is_sold_while_people_count_stays_sold(): void
    {
        $sheet = $this->sheet();
        $this->counts($sheet, [$this->saree => 9]);
        app(StockBook::class)->move($this->saree, Kind::Sold, -4);
        app(StockBook::class)->move($this->saree, Kind::Bought, 6, 20000);
        $this->counts($sheet, [$this->saree => 9]);
        $this->close($sheet);
        // One was missing: 10 - 4 + 6 - 1.
        $this->assertSame(11, $this->here($this->saree));
    }

    public function test_the_page_that_is_older_than_the_count_cannot_close_it(): void
    {
        $sheet = $this->sheet();
        $this->assertSame('empty', $this->refused(fn () => $this->close($sheet)));
        $this->counts($sheet, [$this->saree => 9]);
        $seen = SheetSums::sign(SheetSums::of($sheet));
        $this->counts($sheet, [$this->mug => 1], self::B);
        $this->assertSame('moved', $this->refused(fn () => app(CloseSheet::class)($sheet->id, Kind::Lost, $seen)));
        $this->assertSame(10, $this->here($this->saree));
        $this->assertSame('one_open', $this->refused(fn () => $this->sheet()));

        app(CloseSheet::class)->leave($sheet->id);
        $this->assertSame([10, 5], [$this->here($this->saree), $this->here($this->mug)]);
        $this->assertNotSame($sheet->id, $this->sheet()->id);
    }

    public function test_a_difference_that_would_go_below_zero_changes_nothing_at_all(): void
    {
        $sheet = $this->sheet();
        $this->counts($sheet, [$this->mug => 9, $this->saree => 2]);
        app(StockBook::class)->move($this->saree, Kind::Sold, -9);
        $this->assertSame('short', $this->refused(fn () => $this->close($sheet)));
        $this->assertSame([1, 5, 'open'], [$this->here($this->saree), $this->here($this->mug), $sheet->refresh()->state]);
    }

    public function test_a_person_puts_one_right_or_takes_it_off_and_says_that_the_rest_is_not_there(): void
    {
        $bags = Category::query()->create(['name' => 'Bags']);
        $bag = $this->thing('Bag', 3, $bags->id);
        $purse = $this->thing('Purse', 2, $bags->id);
        $sheet = $this->sheet($bags->id);
        $write = app(WriteCounts::class);
        $this->counts($sheet, [$bag => 1]);
        $this->counts($sheet, [$bag => 4], self::B);
        $write->instead($sheet, (string) Str::uuid(), $bag, 3);
        $this->assertSame([$bag => ['found' => 3, 'book' => 3]], SheetSums::of($sheet));
        $write->instead($sheet, (string) Str::uuid(), $bag, null);
        $this->assertSame([], SheetSums::of($sheet));
        $write->instead($sheet, (string) Str::uuid(), $bag, 2);
        $write->nothingElse($sheet, (string) Str::uuid());
        $this->close($sheet, Kind::Corrected);
        // The other categories were not on this sheet.
        $this->assertSame([2, 0, 10, 5], [$this->here($bag), $this->here($purse), $this->here($this->saree), $this->here($this->mug)]);
    }

    public function test_one_counted_again_belongs_to_the_book_of_now(): void
    {
        $sheet = $this->sheet();
        $write = app(WriteCounts::class);
        $this->counts($sheet, [$this->saree => 5, $this->mug => 5]);
        $this->counts($sheet, [$this->saree => 5], self::B);
        app(StockBook::class)->move($this->saree, Kind::Sold, -9);
        app(StockBook::class)->move($this->mug, Kind::Sold, -2);
        $this->counts($sheet, [$this->saree => 0, $this->mug => 5]);
        $this->assertSame('short', $this->refused(fn () => $this->close($sheet)));
        // One saree and three mugs lie there now. The mug is typed on the phone that counted it.
        $write->instead($sheet, (string) Str::uuid(), $this->saree, 1);
        app(WriteCounts::class)($sheet, self::A, [$this->mug => 3], [$this->mug => self::B]);
        app(WriteCounts::class)($sheet, self::A, [$this->mug => 3], [$this->mug => self::B]);
        $this->assertSame([$this->saree => ['found' => 1, 'book' => 1], $this->mug => ['found' => 3, 'book' => 3]], SheetSums::of($sheet));
        // The phones still know their own numbers. Only what they find from here on is added.
        $this->counts($sheet, [$this->saree => 5], self::B);
        $this->assertSame(1, SheetSums::of($sheet)[$this->saree]['found']);
        $this->counts($sheet, [$this->saree => 6], self::B);
        $this->assertSame(2, SheetSums::of($sheet)[$this->saree]['found']);
        $this->assertSame(1, $this->close($sheet, Kind::Corrected));
        $this->assertSame([2, 3], [$this->here($this->saree), $this->here($this->mug)]);
    }

    /** @return array<int, int> what could not stand */
    private function typed(Sheet $sheet, int $id, int $pieces, string $hand = self::A, ?string $sign = null): array
    {
        return app(WriteCounts::class)($sheet, $hand, [$id => $pieces], [$id => $sign ?? (string) Str::uuid()]);
    }

    /** One person, one phone: put right on "Look it over", and the phone still shows its old number. */
    public function test_a_number_typed_on_the_phone_takes_the_place_of_one_put_right(): void
    {
        $sheet = $this->sheet();
        $this->counts($sheet, [$this->saree => 5, $this->mug => 5]);
        app(WriteCounts::class)->instead($sheet, (string) Str::uuid(), $this->saree, 10);
        $this->assertSame([], $this->typed($sheet, $this->saree, 10, sign: self::B));
        // The same message again, and then one more scanned, which goes up under the sign that is still there.
        $this->typed($sheet, $this->saree, 10, sign: self::B);
        $this->assertSame(10, SheetSums::of($sheet)[$this->saree]['found']);
        $this->typed($sheet, $this->saree, 11, sign: self::B);
        $this->assertSame(11, SheetSums::of($sheet)[$this->saree]['found']);

        $this->actingAs($this->owner)->post("/s/rongdhonu/stock/$this->mug/count", ['found' => '4', 'seen' => 5, 'why' => 'lost', 'one' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->enter();
        $this->typed($sheet, $this->mug, 4);
        $this->close($sheet);
        $this->assertSame([11, 4], [$this->here($this->saree), $this->here($this->mug)]);
    }

    public function test_taken_off_and_the_same_number_typed_again(): void
    {
        $sheet = $this->sheet();
        $this->typed($sheet, $this->saree, 4);
        app(WriteCounts::class)->instead($sheet, (string) Str::uuid(), $this->saree, null);
        $this->typed($sheet, $this->saree, 4);
        app(WriteCounts::class)->nothingElse($sheet, (string) Str::uuid());
        $this->assertSame([4, 0], [SheetSums::of($sheet)[$this->saree]['found'], SheetSums::of($sheet)[$this->mug]['found']]);
    }

    public function test_the_book_is_that_of_the_hand_that_began_first_and_still_counts(): void
    {
        $sheet = $this->sheet();
        $this->counts($sheet, [$this->saree => 2]);
        app(WriteCounts::class)->instead($sheet, (string) Str::uuid(), $this->saree, null);
        $this->counts($sheet, [$this->saree => 5], self::B);
        app(StockBook::class)->move($this->saree, Kind::Sold, -3);
        $this->counts($sheet, [$this->saree => 3]);
        $this->close($sheet);
        $this->assertSame(3, $this->here($this->saree));
    }

    public function test_a_typed_number_is_not_guessed_when_others_counted_too_and_the_stock_moved(): void
    {
        $sheet = $this->sheet();
        $this->counts($sheet, [$this->saree => 5]);
        $this->counts($sheet, [$this->saree => 4], self::B);
        // A slip is put right as long as nothing moved.
        $this->assertSame([], $this->typed($sheet, $this->saree, 5, self::B));
        $this->assertSame(10, SheetSums::of($sheet)[$this->saree]['found']);
        app(StockBook::class)->move($this->saree, Kind::Sold, -2);
        $sent = ['hand' => self::A, 'found' => [['id' => $this->saree, 'pieces' => 3, 'typed' => (string) Str::uuid()]]];
        $this->actingAs($this->owner)->postJson("/s/rongdhonu/stock/sheets/$sheet->id/counts", $sent)->assertOk()->assertJson(['left' => [['id' => $this->saree, 'pieces' => 5]], 'all' => [['id' => $this->saree, 'pieces' => 10]]]);
        $this->enter();
        $this->close($sheet);
        $this->assertSame(8, $this->here($this->saree));
    }

    public function test_a_size_that_moved_to_another_category_is_counted_alone_once(): void
    {
        [$bags, $toys] = [Category::query()->create(['name' => 'Bags']), Category::query()->create(['name' => 'Toys'])];
        $bag = $this->thing('Bag', 10, $bags->id);
        $sheet = $this->sheet($bags->id);
        $this->counts($sheet, [$bag => 9]);
        Product::query()->whereKey(Variant::query()->findOrFail($bag)->product_id)->update(['category_id' => $toys->id]);
        $this->actingAs($this->owner)->post("/s/rongdhonu/stock/$bag/count", ['found' => '9', 'seen' => 10, 'why' => 'lost', 'one' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->enter();
        $this->close($sheet);
        $this->assertSame(9, $this->here($bag));
    }

    public function test_the_list_of_old_counts_leaves_out_what_was_taken_off(): void
    {
        $sheet = $this->sheet();
        $this->counts($sheet, [$this->saree => 10, $this->mug => 5]);
        app(WriteCounts::class)->instead($sheet, (string) Str::uuid(), $this->mug, null);
        $this->close($sheet);
        $this->actingAs($this->owner)->get('/s/rongdhonu/stock/sheets')->assertInertia(fn ($page) => $page->where('sheets.0.sizes', 1));
    }

    /** Two hands, sales, "Look it over" and typed numbers in any order: the book is what lies there. */
    public function test_any_order_of_counting_and_selling_ends_with_the_shelf(): void
    {
        for ($round = 0; $round < 60; $round++) {
            mt_srand($round);
            $id = $this->thing("T$round", mt_rand(5, 20));
            $sheet = $this->sheet();
            $left = $shelf = mt_rand(3, 20);
            $hands = [self::A => 0, self::B => 0];
            $log = ["shelf $shelf, book {$this->here($id)}"];
            for ($step = 0; $step < 10; $step++) {
                $hand = array_rand($hands);
                $do = mt_rand(0, 4);
                if ($do < 2 && $left > 0) {
                    $n = mt_rand(1, $left);
                    $left -= $n;
                    $this->counts($sheet, [$id => $hands[$hand] += $n], $hand);
                    $log[] = "$hand[0] +$n";
                } elseif ($do === 2 && $shelf > $left && $this->here($id) > 0) {
                    app(StockBook::class)->move($id, Kind::Sold, -1);
                    $shelf--;
                    $log[] = 'sold';
                } elseif ($do === 3) {
                    app(WriteCounts::class)->instead($sheet, (string) Str::uuid(), $id, $shelf);
                    $left = 0;
                    $log[] = "looked $shelf";
                } elseif ($do === 4 && $hands[$hand === self::A ? self::B : self::A] === 0) {
                    // Nobody else has counted this size with a phone: what is typed is all that lies there.
                    if ($this->typed($sheet, $id, $shelf, $hand) === []) {
                        $hands[$hand] = $shelf;
                    } else {
                        // This phone never had the size, and somebody looked it over.
                        app(WriteCounts::class)->instead($sheet, (string) Str::uuid(), $id, $shelf);
                    }
                    $left = 0;
                    $log[] = "$hand[0] typed $shelf";
                }
            }
            app(WriteCounts::class)->instead($sheet, (string) Str::uuid(), $id, $shelf);
            if ($left === 0 && $round % 2 === 0) {
                $this->typed($sheet, $id, $shelf);
            }
            $this->close($sheet);
            $this->assertSame($shelf, $this->here($id), implode(', ', $log));
        }
    }

    /** Each has a pile, and a typed number is what lies in the own pile. One that is not taken sends the person to "Look it over". */
    public function test_two_piles_in_any_order_end_with_the_shelf(): void
    {
        $refused = 0;
        for ($round = 0; $round < 80; $round++) {
            mt_srand($round);
            $id = $this->thing("P$round", mt_rand(8, 20));
            $sheet = $this->sheet();
            $pile = $open = [self::A => mt_rand(1, 9), self::B => mt_rand(1, 9)];
            $has = [self::A => 0, self::B => 0];
            $log = [json_encode(array_values($pile))." book {$this->here($id)}"];
            $look = function () use (&$open, &$pile, &$log, $sheet, $id): void {
                app(WriteCounts::class)->instead($sheet, (string) Str::uuid(), $id, array_sum($pile));
                $open = [self::A => 0, self::B => 0];
                $log[] = 'looked '.array_sum($pile);
            };
            for ($step = 0; $step < 10; $step++) {
                $hand = array_rand($pile);
                $do = mt_rand(0, 5);
                if ($do < 2 && $open[$hand] > 0) {
                    $n = mt_rand(1, $open[$hand]);
                    $open[$hand] -= $n;
                    $this->counts($sheet, [$id => $has[$hand] += $n], $hand);
                    $log[] = "$hand[0] +$n";
                } elseif ($do === 2 && $pile[$hand] > $open[$hand] && $this->here($id) > 0) {
                    app(StockBook::class)->move($id, Kind::Sold, -1);
                    $pile[$hand]--;
                    $log[] = "$hand[0] sold";
                } elseif ($do === 3 || $do === 4) {
                    $log[] = "$hand[0] typed $pile[$hand]";
                    if ($this->typed($sheet, $id, $pile[$hand], $hand) === []) {
                        $has[$hand] = $pile[$hand];
                        $open[$hand] = 0;
                    } else {
                        $refused++;
                        $look();
                    }
                } elseif ($do === 5) {
                    $look();
                }
            }
            if (array_sum($open) > 0 || SheetSums::of($sheet) === []) {
                $look();
            }
            $this->close($sheet);
            $this->assertSame(array_sum($pile), $this->here($id), implode(', ', $log));
        }
        $this->assertGreaterThan(5, $refused);
    }

    public function test_a_typed_number_after_look_it_over_never_throws_away_what_others_counted(): void
    {
        $sheet = $this->sheet();
        $this->counts($sheet, [$this->saree => 5]);
        $this->counts($sheet, [$this->saree => 4], self::B);
        app(WriteCounts::class)->instead($sheet, (string) Str::uuid(), $this->saree, 10);
        $this->assertSame([$this->saree => 5], $this->typed($sheet, $this->saree, 6));
        // A phone that never saw this size, and one that has only a part of it.
        $this->counts($sheet, [$this->mug => 3]);
        app(WriteCounts::class)->instead($sheet, (string) Str::uuid(), $this->mug, 5);
        $this->assertSame([$this->mug => 0], $this->typed($sheet, $this->mug, 2, self::B));
        $this->assertSame([$this->mug => 3], $this->typed($sheet, $this->mug, 3));
        $this->close($sheet);
        $this->assertSame([10, 5], [$this->here($this->saree), $this->here($this->mug)]);
    }

    public function test_nobody_found_anything_and_the_stock_moved(): void
    {
        $sheet = $this->sheet();
        $this->counts($sheet, [$this->saree => 1, $this->mug => 1]);
        $this->counts($sheet, [$this->saree => 0, $this->mug => 0]);
        app(StockBook::class)->move($this->saree, Kind::Bought, 5, 20000);
        app(StockBook::class)->move($this->mug, Kind::Sold, -3);
        $this->typed($sheet, $this->saree, 0, self::B);
        $this->typed($sheet, $this->mug, 0, self::B);
        $this->close($sheet);
        $this->assertSame([0, 0], [$this->here($this->saree), $this->here($this->mug)]);
    }

    public function test_taken_off_and_found_again(): void
    {
        $sheet = $this->sheet();
        $this->counts($sheet, [$this->saree => 4, $this->mug => 5]);
        app(WriteCounts::class)->instead($sheet, (string) Str::uuid(), $this->saree, null);
        $this->counts($sheet, [$this->saree => 4]);
        $this->assertSame([$this->mug], array_keys(SheetSums::of($sheet)));
        app(StockBook::class)->move($this->saree, Kind::Sold, -3);
        $this->counts($sheet, [$this->saree => 6]);
        $this->assertSame(['found' => 2, 'book' => 7], SheetSums::of($sheet)[$this->saree]);
    }

    public function test_one_size_counted_alone_goes_into_the_open_count_too(): void
    {
        $sheet = $this->sheet();
        $this->counts($sheet, [$this->saree => 9]);
        $this->actingAs($this->owner)->post("/s/rongdhonu/stock/$this->saree/count", ['found' => '9', 'seen' => 10, 'why' => 'lost', 'one' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->enter();
        $this->close($sheet);
        $this->assertSame(9, $this->here($this->saree));
    }

    public function test_a_size_that_does_not_belong_can_be_taken_off_and_is_not_scanned(): void
    {
        $bags = Category::query()->create(['name' => 'Bags']);
        $bag = $this->thing('Bag', 3, $bags->id);
        Codes::give(Variant::query()->findOrFail($this->saree), '8901234567894');
        $sheet = $this->sheet($bags->id);
        $this->counts($sheet, [$bag => 3, $this->saree => 1]);
        $at = "/s/rongdhonu/stock/sheets/$sheet->id";
        $this->actingAs($this->owner)->getJson("$at/code?c=8901234567894")->assertUnprocessable()->assertJsonPath('message', __('stock.code_elsewhere', ['name' => 'Saree', 'category' => 'Bags']));
        $this->post("$at/sizes/$this->saree", ['pieces' => null])->assertRedirect()->assertSessionHasNoErrors();
        $this->post("$at/sizes/$this->mug", ['pieces' => '1'])->assertNotFound();
        $this->enter();
        // One that went out of use meanwhile holds nothing up.
        $empty = $this->thing('Empty', 0, $bags->id);
        $this->counts($sheet, [$empty => 2]);
        Variant::query()->findOrFail($empty)->update(['active' => false]);
        $this->assertSame('unused', $this->refused(fn () => $this->close($sheet)));
        $this->post("$at/sizes/$empty", ['pieces' => null])->assertRedirect()->assertSessionHasNoErrors();
        $this->enter();
        $this->assertSame([$bag], array_keys(SheetSums::of($sheet)));
        $this->assertSame(0, $this->close($sheet));
    }

    public function test_a_code_goes_to_another_size_when_its_own_is_out_of_use_and_never_doubles_an_own_code(): void
    {
        [$old, $binned, $new] = array_map(fn (string $name) => Variant::query()->findOrFail($this->thing($name, 0)), ['Old', 'Binned', 'New']);
        Codes::give($old, '111111');
        Codes::give($binned, '222222');
        $old->update(['active' => false]);
        $binned->product->forceFill(['status' => 'draft', 'binned_at' => now()])->save();
        $this->assertTrue(Codes::give($new, '111111'));
        $this->assertTrue(Codes::give($new, '222222'));
        $this->assertSame([$new->id, null], [Codes::find('222222')?->id, $old->refresh()->barcode]);
        Variant::query()->findOrFail($this->mug)->update(['sku' => 'MUG-1']);
        $this->assertFalse(Codes::give($new, 'mug-1'));
        $this->assertSame('222222', $new->refresh()->barcode);
    }

    public function test_an_own_code_that_stands_under_the_bars_of_another_size_is_not_taken(): void
    {
        $this->assertTrue(Codes::give(Variant::query()->findOrFail($this->mug), 's-100'));
        $form = fn (int $id) => ['name' => 'Same', 'status' => 'live', 'variants' => [['id' => $id, 'price' => '500', 'sku' => 'S-100']], 'version' => null];
        $of = fn (int $id) => '/s/rongdhonu/products/'.Variant::query()->findOrFail($id)->product_id;
        [$saree, $mug] = [$of($this->saree), $of($this->mug)];
        $this->actingAs($this->owner)->post($saree, $form($this->saree))->assertSessionHasErrors(['variants.0.sku' => __('products.code_taken')]);
        $this->post($mug, $form($this->mug))->assertSessionDoesntHaveErrors('variants.0.sku');

        // One that has such a code from before can still be saved.
        $this->enter();
        Variant::query()->whereKey($this->saree)->update(['sku' => 'S-100']);
        $this->post($saree, $form($this->saree))->assertSessionDoesntHaveErrors('variants.0.sku');
        // The size with the bars goes in the same form, and its code to another one.
        $this->enter();
        $shirt = Product::query()->create(['name' => 'Shirt', 'status' => 'live', 'option1_name' => 'Size']);
        [$m, $l] = array_map(fn (string $size) => Variant::query()->create(['product_id' => $shirt->id, 'price' => 50000, 'option1' => $size]), ['M', 'L']);
        $this->assertTrue(Codes::give($m, '8901234'));
        $this->post("/s/rongdhonu/products/$shirt->id", ['name' => 'Shirt', 'status' => 'live', 'option1_name' => 'Size', 'variants' => [['id' => $l->id, 'price' => '500', 'option1' => 'L', 'sku' => '8901234']], 'version' => null])->assertSessionDoesntHaveErrors('variants.0.sku');
    }

    public function test_the_database_holds_the_rules_too(): void
    {
        $sheet = $this->sheet();
        $this->counts($sheet, [$this->saree => 2]);
        $this->assertSame('42501', $this->refused(fn () => SheetCount::query()->toBase()->update(['book' => 1])));
        $this->assertSame('23514', $this->refused(fn () => $this->counts($sheet, [$this->saree => -1])));
        $this->close($sheet);
        $this->assertSame('PS006', $this->refused(fn () => SheetCount::query()->toBase()->update(['pieces' => 1])));
        $this->assertSame('PS006', $this->refused(fn () => SheetCount::query()->toBase()->delete()));
        $this->assertSame('PS006', $this->refused(fn () => $sheet->refresh()->update(['state' => 'open'])));
    }

    public function test_nothing_is_added_to_a_size_out_of_use_but_a_return_still_comes_in(): void
    {
        $old = $this->thing('Old', 1);
        app(StockBook::class)->move($old, Kind::Sold, -1);
        Variant::query()->findOrFail($old)->update(['active' => false]);
        foreach ([Kind::Bought, Kind::Corrected, Kind::Opening] as $kind) {
            $this->assertSame('unused', $this->refused(fn () => app(StockBook::class)->move($old, $kind, 1, $kind === Kind::Corrected ? null : 100)));
        }
        app(StockBook::class)->move($old, Kind::Returned, 1);
        $this->assertSame(1, $this->here($old));
    }

    public function test_a_code_finds_one_size_of_this_shop(): void
    {
        $saree = Variant::query()->findOrFail($this->saree);
        $mug = Variant::query()->findOrFail($this->mug);
        $mug->update(['sku' => 'MUG-1']);
        $this->assertTrue(Codes::give($saree, '8901234567894'));
        $this->assertFalse(Codes::give($mug, '8901234567894'));
        $this->assertTrue(Codes::give($mug, 'mug-abc'));
        $this->assertSame([$this->saree, $this->mug, $this->mug, null, null], array_map(fn (string $code) => Codes::find($code)?->id, [' 8901234567894 ', 'MUG-ABC', 'mug-1', 'x', str_repeat('9', 90)]));
        $plain = Variant::query()->findOrFail($this->thing('Plain', 1));
        $this->assertSame(sprintf('P%05d', $plain->id), Codes::own($plain));
        $this->assertSame(sprintf('P%05d', $plain->id), Codes::own($plain->refresh()));

        $other = $this->shop($this->person('+8801712000009', 'Other'), 'onno');
        app(Tenant::class)->enter($other);
        $this->assertNull(Codes::find('8901234567894'));
        // The same maker's code in another shop is no quarrel.
        $theirs = Variant::query()->findOrFail($this->thing('Theirs', 1));
        $this->assertTrue(Codes::give($theirs, '8901234567894'));
    }

    public function test_the_pages(): void
    {
        $this->actingAs($this->owner)->post('/s/rongdhonu/stock/sheets')->assertRedirect();
        $this->enter();
        $sheet = Sheet::query()->sole();
        $base = "/s/rongdhonu/stock/sheets/$sheet->id";
        // A second person lands on the same sheet.
        $this->post('/s/rongdhonu/stock/sheets')->assertRedirect(route('sheets.show', ['shop' => 'rongdhonu', 'sheet' => $sheet->id]));
        $this->get('/s/rongdhonu/stock/sheets')->assertOk();
        $this->get($base)->assertOk();
        $this->post("/s/rongdhonu/stock/$this->saree/barcode", ['barcode' => 'bad code!'])->assertSessionHasErrors('barcode');
        $this->post("/s/rongdhonu/stock/$this->saree/barcode", ['barcode' => '890123'])->assertSessionHasNoErrors();
        $this->getJson("$base/code?c=890123")->assertOk()->assertJsonPath('id', $this->saree);
        $this->getJson("$base/code?c[]=890123")->assertNotFound();
        $this->getJson("$base/code?c=nothing")->assertNotFound();

        $this->postJson("$base/counts", ['hand' => self::A, 'found' => [['id' => $this->saree, 'pieces' => 8], ['id' => $this->mug, 'pieces' => 6]]])->assertOk()->assertJsonPath('all.0.pieces', 8);
        $this->postJson("$base/counts", ['hand' => 'x', 'found' => [['id' => $this->saree, 'pieces' => 8]]])->assertUnprocessable();
        $this->postJson("$base/counts", ['hand' => self::A, 'found' => [['id' => 999999, 'pieces' => 8]]])->assertNotFound();

        $page = $this->get("$base/review")->assertOk();
        $this->assertSame([$this->saree, $this->mug], array_column($page->inertiaProps('rows'), 'id'));
        $this->assertSame([1, 2, 0, ['amount' => -20000, 'unknown' => 0]], [$page->inertiaProps('more'), $page->inertiaProps('fewer'), $page->inertiaProps('missing'), $page->inertiaProps('worth')]);
        $this->post("$base/close", ['seen' => $page->inertiaProps('seen')])->assertSessionHasErrors('why');
        $this->post("$base/close", ['seen' => 'old', 'why' => 'lost'])->assertSessionHasErrors('sheet');
        $this->post("$base/close", ['seen' => $page->inertiaProps('seen'), 'why' => 'lost'])->assertSessionHasNoErrors();
        $this->enter();
        $this->assertSame([8, 6], [$this->here($this->saree), $this->here($this->mug)]);
        $this->postJson("$base/counts", ['hand' => self::A, 'found' => [['id' => $this->saree, 'pieces' => 8]]])->assertConflict();
        $this->get($base)->assertRedirect("$base/review");
        $this->get("$base/review")->assertOk();
    }

    public function test_other_people_and_other_shops_stay_out(): void
    {
        $sheet = $this->sheet();
        $packer = $this->person('+8801712000002', 'Rafi');
        $this->seat($this->shop, $packer, Role::Packer);
        $stranger = $this->person('+8801712000003', 'Other');
        $this->shop($stranger, 'onno');
        $this->actingAs($packer)->get("/s/rongdhonu/stock/sheets/$sheet->id/review")->assertForbidden();
        $this->actingAs($packer)->post("/s/rongdhonu/stock/sheets/$sheet->id/close", [])->assertForbidden();
        $this->actingAs($stranger)->get("/s/rongdhonu/stock/sheets/$sheet->id")->assertNotFound();
        foreach (['', '/review', '/code?c=1'] as $path) {
            $this->actingAs($stranger)->get("/s/onno/stock/sheets/$sheet->id$path")->assertNotFound();
        }
        $this->actingAs($stranger)->post("/s/onno/stock/$this->saree/barcode", ['barcode' => '123456'])->assertNotFound();
    }
}
