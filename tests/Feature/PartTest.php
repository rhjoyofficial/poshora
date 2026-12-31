<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Buying\Actions\Buy;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Couriers\Actions\KeepAnswer;
use App\Modules\Couriers\Actions\StartParcel;
use App\Modules\Couriers\Enums\Phase;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Couriers\Said;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Actions\TakePart;
use App\Modules\Orders\Actions\TakePayment;
use App\Modules\Orders\Actions\WriteOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\OrderRefused;
use App\Modules\Orders\StaffOrder;
use App\Modules\Payouts\Books;
use App\Modules\Payouts\Dues;
use App\Modules\Profit\ByProduct;
use App\Modules\Profit\Facts;
use App\Modules\Profit\Khata;
use App\Modules\Profit\Models\OrderCost;
use App\Modules\Profit\Period;
use App\Modules\Returns\Actions\AskReturn;
use App\Modules\Returns\Actions\CheckReturn;
use App\Modules\Returns\ReturnRefused;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\Models\Level;
use App\Modules\Stock\StockBook;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** The buyer keeps some pieces and gives the rest back at the door. */
final class PartTest extends TestCase
{
    private User $owner;

    private Shop $shop;

    private int $saree;

    private int $mug;

    private int $phone = 1819336200;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->person();
        $this->shop = $this->shop($this->owner);
        $this->enter();
        ShopFront::mine()->update(['marks' => ['part']]);
        $this->saree = $this->thing('Saree', 185000);
        $this->mug = $this->thing('Mug', 40000);
        $this->bought($this->saree, 10, 1200000);
        $this->bought($this->mug, 10, 200000);
    }

    private function enter(): void
    {
        app(Tenant::class)->actAs($this->owner->id);
        app(Tenant::class)->enter($this->shop);
    }

    private function thing(string $name, int $price): int
    {
        return Variant::query()->create(['product_id' => Product::query()->create(['name' => $name, 'status' => 'live'])->id, 'price' => $price])->id;
    }

    private function bought(int $variant, int $pieces, int $amount): void
    {
        app(Buy::class)(
            ['day' => now('Asia/Dhaka')->toDateString(), 'supplier_id' => null, 'transport' => 0, 'paid' => $amount, 'how' => 'cash', 'bill' => null, 'note' => null],
            [$variant => ['quantity' => $pieces, 'amount' => $amount]], (string) Str::uuid(),
        );
    }

    /** 3 sarees and a mug: 5,550 + 400 + 70 = 6,020 taka. */
    private function sent(int $sarees = 3, int $mugs = 1, ?string $parcel = null, int $lowered = 0): Order
    {
        $order = app(WriteOrder::class)->take(
            new StaffOrder(new Buyer('Labonee', '+880'.$this->phone++, 'House 14', 'dhaka'), Basket::of(array_filter([$this->saree => $sarees, $this->mug => $mugs])), 7000, $lowered, 7000 - $lowered + 185000 * $sarees + 40000 * $mugs),
            'hand', (string) Str::uuid(),
        );
        $order = $this->go($order, OrderState::Confirmed, OrderState::Packed);
        if ($parcel !== null) {
            app(StartParcel::class)->byHand($order->id, $order->version, 'Pathao', $parcel);
            $order->refresh();
        }

        return $order->state === OrderState::Sent ? $order : $this->go($order, OrderState::Sent);
    }

    private function go(Order $order, OrderState ...$steps): Order
    {
        foreach ($steps as $to) {
            $order = app(MoveOrder::class)($order->id, $to, $order->version, true);
        }

        return $order;
    }

    /** @param array<int, int> $back */
    private function part(Order $order, array $back, int $took): Order
    {
        return app(TakePart::class)($order->id, $back, $took, $order->version);
    }

    private function charge(Order $order, int $amount): void
    {
        OrderCost::query()->create(['order_id' => $order->id, 'source' => 'person', 'amount' => $amount]);
    }

    /** @return array{good: int, damaged: int, missing: int, wrong: int} */
    private function said(int $good = 0, int $damaged = 0, int $missing = 0, int $wrong = 0): array
    {
        return ['good' => $good, 'damaged' => $damaged, 'missing' => $missing, 'wrong' => $wrong];
    }

    private function month(): Period
    {
        return Period::month(now('Asia/Dhaka')->format('Y-m')) ?? $this->fail('No such month.');
    }

    /** @return array<string, mixed> */
    private function khata(): array
    {
        return app(Khata::class)->of($this->month());
    }

    private function free(int $variant): int
    {
        return Level::query()->findOrFail($variant)->on_hand;
    }

    private function shelf(): float
    {
        return (float) Level::query()->toBase()->selectRaw('sum(on_hand * unit_cost) as worth')->value('worth');
    }

    /** @param array<string, mixed> $data
     * @return TestResponse<Response> */
    private function press(Order $order, array $data, ?User $by = null, string $slug = 'rongdhonu'): TestResponse
    {
        $answer = $this->actingAs($by ?? $this->owner)->post("/s/$slug/orders/$order->id/part", $data + ['seen' => $order->version, 'took' => '2320', 'back' => []]);
        $this->enter();

        return $answer;
    }

    private function line(Order $order, int $variant): int
    {
        return $order->lines()->where('variant_id', $variant)->firstOrFail()->id;
    }

    public function test_goods_and_money_of_the_kept_pieces_are_a_sale_and_the_rest_waits_to_be_looked_at(): void
    {
        $order = $this->part($this->sent(), [$this->saree => 2], 232000);
        $this->charge($order, 13000);

        $this->assertSame([OrderState::Delivered, 232000, 370000, 602000], [$order->state, $order->total, $order->untaken, $order->total + $order->untaken]);
        // Not on the shelf before somebody has seen them.
        $this->assertSame([7, 9], [$this->free($this->saree), $this->free($this->mug)]);
        // One saree 1,200 and the mug 200 are gone.
        $khata = $this->khata();
        $this->assertSame([232000, 140000, 13000, 79000], [$khata['sales'], $khata['goods'], $khata['courier'], $khata['left']]);
        $this->assertSame(['orders' => 1, 'worth' => 240000], $khata['unchecked']);

        app(CheckReturn::class)($order->id, [$this->saree => $this->said(good: 1, damaged: 1)], null);
        $khata = $this->khata();
        $this->assertSame([8, 9], [$this->free($this->saree), $this->free($this->mug)]);
        $this->assertSame([120000, -41000, ['orders' => 0, 'worth' => 0]], [$khata['damaged'], $khata['left'], $khata['unchecked']]);
        $this->assertSame(1400000.0 - 140000 - 120000, $this->shelf());

        $products = app(ByProduct::class)->of($this->month())['products'];
        $sarees = $products[Variant::query()->findOrFail($this->saree)->product_id];
        $this->assertSame([1, 2], [$sarees['pieces'], $sarees['back']]);
        $this->assertSame(['part', 'delivered'], $order->events()->reorder()->orderByDesc('id')->whereIn('kind', ['part', 'delivered'])->pluck('kind')->all());
    }

    public function test_it_can_be_said_after_the_courier_marked_it_delivered_and_taken_back_before_it_is_opened(): void
    {
        $order = $this->part($this->go($this->sent(), OrderState::Delivered), [$this->saree => 1, $this->mug => 1], 377000);
        $this->assertSame([377000, 225000], [$order->total, $order->untaken]);

        $order = $this->go($order, OrderState::Sent)->refresh();
        $this->assertSame([OrderState::Sent, null, 602000, 0], [$order->state, $order->came_back, $order->total, $order->untaken]);
        $this->assertSame(['orders' => 0, 'worth' => 0], $this->khata()['unchecked']);

        $order = $this->part($order, [$this->mug => 1], 562000);
        app(CheckReturn::class)($order->id, [$this->mug => $this->said(good: 1)], null);
        $this->assertSame('checked', $this->refused(fn () => $this->go($order->refresh(), OrderState::Sent)));
        $this->assertSame('part', $this->refused(fn () => $this->go($order->refresh(), OrderState::Returned)));
    }

    /** @param \Closure(): mixed $work */
    private function refused(\Closure $work): ?string
    {
        try {
            DB::transaction($work);
        } catch (OrderRefused $e) {
            return $e->reason;
        }

        return null;
    }

    public function test_what_is_not_a_part_is_refused(): void
    {
        $order = $this->sent();
        foreach ([[], [$this->saree => 0], [$this->saree => 4], [$this->saree => -1, $this->mug => 1], [$this->saree => 3, $this->mug => 1], [999999 => 1]] as $back) {
            $this->assertSame('part_pieces', $this->refused(fn () => $this->part($order, $back, 0)));
        }
        foreach ([-1, 602001] as $took) {
            $this->assertSame('part_money', $this->refused(fn () => $this->part($order, [$this->saree => 1], $took)));
        }
        $this->assertSame('old_page', $this->refused(fn () => app(TakePart::class)($order->id, [$this->saree => 1], 0, $order->version - 1)));
        $done = $this->part($order, [$this->saree => 1], 417000);
        $this->assertSame('step', $this->refused(fn () => $this->part($done, [$this->mug => 1], 0)));

        $new = $this->go($this->sent(1, 1), OrderState::Returned);
        $this->assertSame('step', $this->refused(fn () => $this->part($new, [$this->mug => 1], 0)));
    }

    public function test_the_database_holds_the_same_rules(): void
    {
        $order = $this->sent();
        $tries = [
            // Money taken off without goods, goods without a delivery, too many, all, half a piece, words, a stranger.
            ['total' => 1, 'untaken' => 601999], ['came_back' => json_encode([$this->saree => 1]), 'took' => 1], ['state' => 'delivered', 'came_back' => json_encode([$this->saree => 1])], ['took' => 5],
            ['state' => 'delivered', 'came_back' => '{"'.$this->saree.'": 2.0}', 'took' => 1], ['state' => 'delivered', 'came_back' => json_encode([$this->saree => 1]), 'took' => 602001],
            ...array_map(fn (array $back) => ['state' => 'delivered', 'came_back' => json_encode($back), 'took' => 1], [
                [$this->saree => 4], [$this->saree => 3, $this->mug => 1], [$this->saree => 1.5], [$this->saree => 'x'], [999999 => 1], [], [$this->saree => 0],
            ]),
            ['state' => 'delivered', 'came_back' => json_encode([$this->saree => 1]), 'took' => 1, 'untaken' => 5],
        ];
        foreach ($tries as $i => $row) {
            $this->assertTrue($this->breaks(fn () => DB::table('orders')->where('id', $order->id)->update($row)), "Try $i went through");
        }

        $order = $this->part($order, [$this->saree => 2], 232000);
        foreach ([['untaken' => 0, 'total' => 602000], ['took' => 1], ['total' => 1], ['came_back' => null, 'untaken' => 0, 'total' => 602000], ['came_back' => json_encode([$this->saree => 1])], ['state' => 'returned']] as $i => $row) {
            $this->assertTrue($this->breaks(fn () => DB::table('orders')->where('id', $order->id)->update($row)), "Change $i went through");
        }
        // Three pieces of two that came back, and a mug that never did.
        foreach ([[$this->saree, 3], [$this->mug, 1]] as [$variant, $good]) {
            $this->assertTrue($this->breaks(fn () => DB::table('return_checks')->insert(['shop_id' => $this->shop->id, 'order_id' => $order->id, 'variant_id' => $variant, 'good' => $good, 'damaged' => 0, 'missing' => 0, 'wrong' => 0])));
        }
    }

    /** @param \Closure(): mixed $work */
    private function breaks(\Closure $work): bool
    {
        try {
            DB::transaction($work);
        } catch (QueryException) {
            return true;
        }

        return false;
    }

    public function test_the_courier_owes_what_was_taken_and_not_what_was_asked(): void
    {
        $order = $this->part($this->sent(parcel: 'A1'), [$this->saree => 2], 232000);
        $this->charge($order, 13000);
        $owed = fn (): int => array_sum(array_column(app(Dues::class)->all(), 'owed'));
        $this->assertSame(219000, $owed());

        // Taken back, the whole amount is on the road again and nothing is owed yet.
        $order = $this->go($order, OrderState::Sent);
        $this->assertSame(0, $owed());
        $order = $this->part($order, [$this->saree => 2], 232000);
        $this->assertSame(219000, $owed());
        $this->assertSame(602000, Parcel::query()->sole()->collect);
        $this->assertSame([219000], array_values(array_map(fn ($one) => $one->owed(), app(Books::class)->open('pathao'))));
    }

    public function test_whatever_happens_the_month_is_cash_less_what_left_the_shelf(): void
    {
        mt_srand(14);
        $this->bought($this->saree, 200, 200 * 131070);
        $this->bought($this->mug, 200, 200 * 20330);
        $bought = 1400000 + 200 * 131070 + 200 * 20330;
        $cash = 0;
        for ($i = 0; $i < 40; $i++) {
            if ($i % 9 === 4) {
                $this->bought($this->saree, 7, $more = 7 * mt_rand(100000, 150000));
                $bought += $more;
            }
            [$sarees, $mugs] = [mt_rand(1, 4), mt_rand(1, 3)];
            $order = $this->sent($sarees, $mugs, lowered: mt_rand(0, 1) * 1500);
            $this->charge($order, $charge = mt_rand(60, 160) * 100);
            $cash -= $charge;
            if (mt_rand(0, 4) === 0) {
                $this->go($order, OrderState::Delivered);
                $cash += $order->total;

                continue;
            }
            $back = array_filter([$this->saree => mt_rand(0, $sarees), $this->mug => mt_rand(0, $mugs)]);
            if ($back === [] || array_sum($back) === $sarees + $mugs) {
                $back = [$this->mug => 1];
            }
            $took = mt_rand(0, 3) === 0 ? mt_rand(0, $order->total) : max(0, $order->total - 185000 * ($back[$this->saree] ?? 0) - 40000 * ($back[$this->mug] ?? 0));
            $order = $this->part($order, $back, $took);
            $cash += $took;
            if (mt_rand(0, 5) === 0) {
                $order = $this->part($this->go($order, OrderState::Sent), $back, $took);
            }
            app(CheckReturn::class)($order->id, array_map(fn (int $pieces) => $this->said($good = mt_rand(0, $pieces), $pieces - $good), $back), null);
        }

        $khata = $this->khata();
        $gone = $bought - $this->shelf();
        // Less than a poisha for each order may be lost in rounding.
        $this->assertEqualsWithDelta($cash - $gone, $khata['left'], 40);
        $products = app(ByProduct::class)->of($this->month());
        // Broken pieces are a loss of the shop, not of a product.
        $this->assertSame($khata['left'] + $khata['damaged'], array_sum(array_column($products['products'], 'left')) - $products['ads_left']);
        $facts = app(Facts::class)->orders($this->month(), 'select sum(cost) as cost from known where sold');
        $this->assertSame($khata['goods'], (int) $facts[0]->cost);
    }

    public function test_the_page_asks_for_pieces_and_money_together(): void
    {
        $order = $this->sent();
        $props = fn (): array => $this->actingAs($this->owner)->get("/s/rongdhonu/orders/$order->id")->assertOk()->inertiaProps('order');
        $this->assertSame(['may' => true, 'told' => false, 'pieces' => 0, 'asked' => 602000, 'over' => 0, 'waits' => false, 'opens' => true], $props()['part']);
        $this->enter();
        $saree = $this->line($order, $this->saree);

        $this->press($order, ['back' => [$saree => '2'], 'took' => 'abc'])->assertSessionHasErrors('took');
        $this->press($order, ['back' => [$saree => '2'], 'took' => '9999'])->assertSessionHasErrors('took');
        $this->press($order, ['back' => [$saree => '9']])->assertSessionHasErrors('back');
        $this->press($order, ['back' => [999999 => '1']])->assertSessionHasErrors('back');
        $this->press($order, ['back' => [$saree => '2'], 'seen' => 1])->assertSessionHasErrors('seen');
        $this->press($order, ['back' => [$saree => '2']])->assertSessionHasNoErrors();
        $this->press($order, ['back' => [$saree => '2']])->assertSessionHasErrors('seen');

        $seen = $props();
        $this->assertSame([370000, 232000, ['may' => false, 'told' => false, 'pieces' => 2, 'asked' => 0, 'over' => 0, 'waits' => true, 'opens' => true]], [$seen['untaken'], $seen['total'], $seen['part']]);
        $this->assertNotContains('part', $seen['marks']);
        $this->assertSame(['sent'], $seen['steps']);
        $list = $this->actingAs($this->owner)->get('/s/rongdhonu/orders?tab=delivered&mark=part')->assertOk();
        $this->assertSame([[$order->id, 'part']], array_map(fn (array $row) => [$row['id'], $row['mark']], $list->inertiaProps('rows')));
        $this->assertContains('part', $list->inertiaProps('marks'));

        $open = $this->actingAs($this->owner)->get("/s/rongdhonu/returns/$order->id")->assertOk()->inertiaProps('order');
        $this->assertSame([2], array_column($open['lines'], 'pieces'));
        $this->get('http://rongdhonu.poshora.test/o/'.$order->token)->assertOk()->assertSee('3,700')->assertSee('2,320')->assertSee(__('shopfront.went_back', ['count' => 2]));
    }

    public function test_only_who_may_can_do_it_and_only_where_it_is_used(): void
    {
        $order = $this->sent();
        $data = ['back' => [$this->line($order, $this->saree) => '2']];
        $packer = $this->person('+8801712000002', 'Rafi');
        $staff = $this->person('+8801712000003', 'Mitu');
        $this->seat($this->shop, $packer, Role::Packer);
        $this->seat($this->shop, $staff, Role::OrderStaff);
        $stranger = $this->person('+8801712000004', 'Other');
        $this->shop($stranger, 'onno');
        $this->enter();

        $this->press($order, $data, $packer)->assertForbidden();
        $this->press($order, $data, $stranger)->assertNotFound();
        $this->press($order, $data, $stranger, 'onno')->assertNotFound();
        ShopFront::mine()->update(['marks' => []]);
        $this->press($order, $data)->assertForbidden();
        ShopFront::mine()->update(['marks' => ['part']]);
        // After "delivered" it changes a sale, and that is for the owner and the manager.
        $order = $this->go($order, OrderState::Delivered);
        $this->press($order, $data, $staff)->assertForbidden();
        $order = $this->go($order, OrderState::Sent);
        $this->press($order, $data, $staff)->assertSessionHasNoErrors();
        $this->assertNotNull($order->refresh()->came_back);

        // It is no mark that a person can put on an order.
        $other = $this->go($this->sent(), OrderState::Delivered);
        $this->actingAs($this->owner)->post("/s/rongdhonu/orders/$other->id/mark", ['mark' => 'part', 'seen' => $other->version])->assertSessionHasErrors();
    }

    public function test_when_the_courier_says_so_it_is_offered_also_where_it_is_switched_off(): void
    {
        ShopFront::mine()->update(['marks' => []]);
        $order = $this->sent(parcel: 'A9');
        $part = fn (): ?array => $this->actingAs($this->owner)->get("/s/rongdhonu/orders/$order->id")->assertOk()->inertiaProps('order.part');
        $this->assertNull($part());
        $this->enter();
        Parcel::query()->where('order_id', $order->id)->sole()->update(['phase' => Phase::Part]);
        $this->assertSame([true, true], [$part()['may'] ?? null, $part()['told'] ?? null]);
        $this->enter();
        $this->press($order, ['back' => [$this->line($order, $this->saree) => '2']])->assertSessionHasNoErrors();
    }

    public function test_a_buyer_can_ask_to_return_only_what_stayed(): void
    {
        $order = $this->part($this->sent(), [$this->saree => 2], 232000);
        ShopFront::mine()->update(['return_days' => 7]);
        try {
            DB::transaction(fn () => app(AskReturn::class)($order->id, 'return', 'damaged', null, [$this->saree => 2]));
            $this->fail('Asked for a piece that is not with the buyer.');
        } catch (ReturnRefused $e) {
            $this->assertSame('pieces', $e->reason);
        }
        $this->assertSame('open', app(AskReturn::class)($order->id, 'return', 'damaged', null, [$this->saree => 1])->refresh()->state);
    }

    private function paid(Order $order, int $amount): Order
    {
        return app(TakePayment::class)($order->id, $amount, 'bkash', null, (string) Str::uuid());
    }

    /** @return array{int, int, int} sale, what is left, what the courier owes */
    private function money(): array
    {
        $khata = $this->khata();

        return [$khata['sales'], $khata['left'], array_sum(array_column(app(Dues::class)->all(), 'owed'))];
    }

    public function test_an_advance_that_is_given_back_was_never_earned_whatever_comes_first(): void
    {
        // 2,000 ahead, the mug for 400 and the delivery of 70 stay, the rider takes nothing, 1,530 goes back.
        $back = [$this->saree => 3];
        foreach (['part first', 'refund first', 'part, corrected, part again'] as $way) {
            DB::beginTransaction();
            $order = app(WriteOrder::class)->take(new StaffOrder(new Buyer('Labonee', '+880'.$this->phone++, 'House 14', 'dhaka'), Basket::of([$this->saree => 3, $this->mug => 1]), 7000, 0, 602000), 'hand', (string) Str::uuid());
            $order = $this->go($this->paid($order, 200000), OrderState::Confirmed, OrderState::Packed);
            app(StartParcel::class)->byHand($order->id, $order->version, 'Pathao', 'A7');
            $order->refresh();
            $order = $order->state === OrderState::Sent ? $order : $this->go($order, OrderState::Sent);
            $this->charge($order, 13000);

            if ($way === 'refund first') {
                $order = $this->part($this->paid($this->go($order, OrderState::Delivered), -153000), $back, 0);
            } else {
                $order = $this->part($order, $back, 0);
                $seen = $this->actingAs($this->owner)->get("/s/rongdhonu/orders/$order->id")->assertOk()->inertiaProps('order.part');
                $this->enter();
                $this->assertSame(153000, $seen['over']);
                $order = $this->paid($order, -153000);
            }
            if ($way === 'part, corrected, part again') {
                $order = $this->part($this->go($order, OrderState::Sent), $back, 0);
            }
            $this->assertSame([47000, 47000 - 20000 - 13000, -13000], $this->money(), $way);
            $this->assertSame([47000, 47000, 0, 0], [$order->total, $order->paid, $order->toCollect(), $order->took], $way);
            DB::rollBack();
            $this->enter();
        }
    }

    public function test_the_rider_cannot_have_taken_more_than_he_was_sent_for(): void
    {
        $order = app(WriteOrder::class)->take(new StaffOrder(new Buyer('Labonee', '+880'.$this->phone++, 'House 14', 'dhaka'), Basket::of([$this->saree => 3, $this->mug => 1]), 7000, 0, 602000), 'hand', (string) Str::uuid());
        $order = $this->go($this->paid($order, 200000), OrderState::Confirmed, OrderState::Packed);
        app(StartParcel::class)->byHand($order->id, $order->version, 'Pathao', 'A7');
        $order = $this->paid($this->go($order->refresh(), OrderState::Sent, OrderState::Delivered), -100000);
        $this->assertSame('part_money', $this->refused(fn () => $this->part($order, [$this->mug => 1], 402001)));
        $this->assertSame(402000, $this->part($order, [$this->mug => 1], 402000)->took);
    }

    public function test_a_piece_that_was_sold_before_it_was_there_and_came_back_takes_no_money_along(): void
    {
        $shawl = $this->thing('Shawl', 100000);
        Variant::query()->whereKey($shawl)->update(['sell_without_stock' => true]);
        $this->bought($shawl, 1, 10000);
        app(StockBook::class)->move($shawl, Kind::Lost, -1);
        $order = app(WriteOrder::class)->take(new StaffOrder(new Buyer('Labonee', '+880'.$this->phone++, 'House 14', 'dhaka'), Basket::of([$shawl => 3]), 7000, 0, 307000), 'hand', (string) Str::uuid());
        $order = $this->part($this->go($order, OrderState::Confirmed, OrderState::Packed, OrderState::Sent), [$shawl => 2], 107000);
        $this->charge($order, 0);
        app(CheckReturn::class)($order->id, [$shawl => $this->said(good: 2)], null);
        $this->bought($shawl, 3, 120000);
        // 1,300 came in: 100 lost, 2 of the 400s are on the shelf, and the one that stayed cost 400.
        $khata = $this->khata();
        $this->assertSame([40000, 10000], [$khata['goods'], $khata['damaged']]);
        $this->assertSame(1400000.0 + 80000, $this->shelf());
    }

    public function test_a_kept_piece_counts_also_when_nobody_knows_what_the_other_one_cost(): void
    {
        $gift = $this->thing('Gift', 50000);
        app(StockBook::class)->move($gift, Kind::Opening, 5);
        $order = app(WriteOrder::class)->take(new StaffOrder(new Buyer('Labonee', '+880'.$this->phone++, 'House 14', 'dhaka'), Basket::of([$this->mug => 1, $gift => 1]), 7000, 0, 97000), 'hand', (string) Str::uuid());
        $order = $this->part($this->go($order, OrderState::Confirmed, OrderState::Packed, OrderState::Sent), [$gift => 1], 47000);
        $this->charge($order, 13000);
        $khata = $this->khata();
        $this->assertSame([47000, 20000, 0], [$khata['sales'], $khata['goods'], $khata['missing']['cost']]);
    }

    public function test_what_stays_is_paid_for_with_its_share_of_the_discount(): void
    {
        $order = $this->sent(2, 0, lowered: 100000);
        // 3,700 less 1,000, half of it stays: 1,350 and the delivery.
        $this->assertSame([135000 + 7000, 270000 + 7000], [$order->dueWithout([$this->saree => 1]), $order->dueWithout([])]);
    }

    public function test_the_word_returned_after_partly_is_about_the_rest(): void
    {
        $order = $this->sent(parcel: 'A8');
        $parcel = Parcel::query()->where('order_id', $order->id)->sole();
        $words = [['partial', Phase::Part], ['on its way', Phase::Moving], ['returned', Phase::Back], ['on hold', Phase::Held], ['delivered', Phase::Delivered], ['hm', Phase::Unknown], ['returned', Phase::Back]];
        foreach ($words as $i => [$word, $phase]) {
            app(KeepAnswer::class)->said($parcel->id, new Said($word, $phase), now()->addSeconds($i + 1));
            $this->assertSame([Phase::Part, OrderState::Sent, $word], [$parcel->refresh()->phase, $order->refresh()->state, $parcel->said]);
        }
        $order = $this->part($order, [$this->saree => 2], 232000);
        app(KeepAnswer::class)->said($parcel->id, new Said('returned', Phase::Back), now()->addMinute());
        $this->assertSame([null, OrderState::Delivered], [$parcel->refresh()->reason, $order->refresh()->state]);
    }

    public function test_the_buyers_page_offers_only_what_stayed(): void
    {
        ShopFront::mine()->update(['return_days' => 7]);
        $order = $this->part($this->sent(), [$this->saree => 2, $this->mug => 1], 192000);
        $page = $this->get('http://rongdhonu.poshora.test/o/'.$order->token.'/return')->assertOk();
        $page->assertDontSee(__('shopfront.ask.bought', ['count' => 3]))->assertDontSee('pieces['.$this->mug.']', false)->assertSee('pieces['.$this->saree.']', false);
        $this->enter();
        $this->assertTrue($this->breaks(fn () => DB::table('return_requests')->insert(['shop_id' => $this->shop->id, 'order_id' => $order->id, 'kind' => 'return', 'reason' => 'damaged', 'pieces' => json_encode([$this->saree => 2])])));
    }
}
