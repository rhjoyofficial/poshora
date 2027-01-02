<?php

namespace Tests\Feature;

use App\Modules\Messages\OwnerSms;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Plans\Jobs\WarnOfPlan;
use App\Modules\Plans\Models\Bill;
use App\Modules\Plans\Room;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Page;
use Tests\PlanCase;

/** What happens to a shop with more orders than its plan has. Runs as the owner of the tables, because only that role can put orders on another day. */
final class PlanTest extends PlanCase
{
    /** @var list<string> */
    protected array $connectionsToTransact = ['owner'];

    protected function rights(): void
    {
        config(['database.default' => 'owner']);
        DB::statement("update plans set orders = case code when 'start' then 3 when 'khata' then 6 when 'karbar' then 9 end");
    }

    public function test_one_order_too_many_stops_nothing_for_a_week(): void
    {
        $this->orders(2, '2027-03-05');
        $this->assertSame('fine', Room::now()->state());
        $this->orders(1, '2027-03-14');
        $this->assertSame(['near', null], [Room::now()->state(), Room::now()->stopsAt()]);
        $fourth = $this->fromThePage();
        // Anybody can send one from the page. It takes its place when the seller says yes.
        $this->assertSame([3, 'near'], [Room::now()->used, Room::now()->state()]);
        $fourth = app(MoveOrder::class)($fourth->id, OrderState::Confirmed, $fourth->refresh()->version);
        $this->stamp($fourth, '2027-03-14 10:00+06');
        $room = Room::now();
        $this->assertSame(['over', 4, 3, '2027-03-21T04:00:00+00:00'], [$room->state(), $room->used, $room->most, $room->stopsAt()?->utc()->toIso8601String()]);
        $this->assertNull($this->refusal($this->fromThePage(...)));

        // Day 8.
        Carbon::setTestNow('2027-03-21 04:00:00');
        $this->assertSame('stopped', Room::now()->state());
        $this->assertSame('closed', $this->refusal($this->fromThePage(...)));
        foreach (['hand', 'message'] as $source) {
            $this->assertSame('plan', $this->refusal(fn () => $this->written($source)));
        }
        // What is there goes on.
        $this->assertSame(OrderState::Packed, app(MoveOrder::class)($fourth->id, OrderState::Packed, $fourth->refresh()->version)->state);

        // The next month begins with nothing.
        Carbon::setTestNow('2027-03-31 18:00:00');
        $this->assertSame([0, 'fine'], [Room::now()->used, Room::now()->state()]);
        $this->assertNull($this->refusal($this->written(...)));
    }

    public function test_a_stranger_cannot_fill_the_plan(): void
    {
        // With the clock of the database, because it writes the moment down itself.
        Carbon::setTestNow();
        $all = array_map(function (): Order {
            // The stranger has many phones and many networks.
            Cache::flush();

            return $this->fromThePage();
        }, range(1, 8));
        $this->assertSame([0, 'fine', null], [Room::now()->used, Room::now()->state(), Room::now()->stopsAt()]);
        $this->assertSame([], DB::select('select shops_to_warn()'));

        foreach (array_slice($all, 0, 4) as $order) {
            app(MoveOrder::class)($order->id, OrderState::Confirmed, $order->refresh()->version);
        }
        $room = Room::now();
        $this->assertSame([4, 'over', 7], [$room->used, $room->state(), (int) round(now()->diffInDays($room->stopsAt()))]);
        $this->assertCount(1, DB::select('select shops_to_warn()'));
        $this->assertNotNull($all[0]->refresh()->getAttribute('counts_from'));
        $this->assertNull($all[7]->refresh()->getAttribute('counts_from'));

        // An order that was opened again begins no second week when it gets its yes.
        DB::table('plan_warnings')->insert(['shop_id' => $this->shop->id, 'kind' => 'crossed', 'about' => now('Asia/Dhaka')->format('Y-m').' start', 'created_at' => now()->subDays(8)]);
        foreach ([OrderState::Cancelled, OrderState::New] as $to) {
            app(MoveOrder::class)($all[0]->id, $to, $all[0]->refresh()->version);
        }
        $this->assertSame([3, 'near'], [Room::now()->used, Room::now()->state()]);
        app(MoveOrder::class)($all[0]->id, OrderState::Confirmed, $all[0]->refresh()->version);
        $this->assertSame('stopped', Room::now()->state());
    }

    public function test_a_yes_in_the_next_month_takes_a_place_there(): void
    {
        $order = $this->fromThePage();
        $this->at($order, '2026-12-20');
        $this->stamp($order, '2026-12-21 10:00+06');
        app(MoveOrder::class)($order->id, OrderState::Confirmed, $order->refresh()->version);
        // The database stamps with its own clock.
        $this->assertTrue(Carbon::parse((string) DB::table('orders')->where('id', $order->id)->value('counts_from'))->isAfter('2026-12-31 18:00:00'));
    }

    /** Whoever orders in the other shop of the seller is just as much a stranger. */
    public function test_an_order_from_woocommerce_counts_after_the_yes_too(): void
    {
        Carbon::setTestNow();
        $order = $this->fromThePage();
        DB::connection('owner')->table('orders')->where('id', $order->id)->update(['source' => 'woo']);
        $this->assertSame(0, Room::now()->used);
        $this->assertSame([], DB::select('select shops_to_warn()'));
        app(MoveOrder::class)($order->id, OrderState::Confirmed, $order->refresh()->version);
        $this->assertSame(1, Room::now()->used);
        $this->assertNotNull($order->refresh()->getAttribute('counts_from'));
    }

    public function test_what_does_not_count(): void
    {
        $this->orders(5, '2027-03-01');
        [$one, $two] = Order::query()->orderBy('id')->limit(2)->get()->all();
        app(MoveOrder::class)($one->id, OrderState::Cancelled, $one->version);
        $this->assertSame([4, 'stopped'], [Room::now()->used, Room::now()->state()]);
        app(MoveOrder::class)($two->id, OrderState::Cancelled, $two->version);
        $this->assertSame([3, 'near'], [Room::now()->used, Room::now()->state()]);
        // Written in the last hour of February in Dhaka.
        $this->at($this->written(), '2027-02-28');
        $this->assertSame(3, Room::now()->used);
    }

    public function test_an_order_that_is_opened_again_counts_from_then(): void
    {
        $this->orders(4, '2027-03-05');
        [$one, $two] = Order::query()->orderBy('id')->limit(2)->get()->all();
        app(MoveOrder::class)($one->id, OrderState::Cancelled, $one->version);
        $this->assertSame('near', Room::now()->state());
        // Too many since the fifth would mean: closed at once, without a word before.
        app(MoveOrder::class)($one->id, OrderState::New, $one->refresh()->version);
        $this->at($one, '2027-03-05');
        $this->stamp($one, now()->toIso8601String());
        $this->assertSame(['over', '2027-03-27T12:00:00+00:00'], [Room::now()->state(), Room::now()->stopsAt()?->utc()->toIso8601String()]);

        // Told once is told. The same trick a week later wins no second week.
        (new WarnOfPlan($this->shop->id))->handle(app(Tenant::class), app(OwnerSms::class));
        $this->enter();
        Carbon::setTestNow('2027-03-26 12:00:00');
        app(MoveOrder::class)($two->id, OrderState::Cancelled, $two->refresh()->version);
        app(MoveOrder::class)($two->id, OrderState::New, $two->refresh()->version);
        $this->stamp($two, now()->toIso8601String());
        $this->assertSame('2027-03-27T12:00:00+00:00', Room::now()->stopsAt()?->utc()->toIso8601String());
        app(MoveOrder::class)($two->id, OrderState::Confirmed, $two->refresh()->version);

        Carbon::setTestNow('2027-03-27 12:00:00');
        $this->assertSame('stopped', Room::now()->state());
        app(MoveOrder::class)($one->id, OrderState::Cancelled, $one->refresh()->version);
        $this->assertSame('near', Room::now()->state());
        $this->orders(1, '2027-03-06');
        $this->assertSame('plan', $this->refusal(fn () => app(MoveOrder::class)($one->id, OrderState::New, $one->refresh()->version)));
        $this->assertSame(OrderState::Cancelled, $one->refresh()->state);
    }

    public function test_who_was_really_back_under_the_number_gets_one_more_week(): void
    {
        $look = function (string $at): void {
            Carbon::setTestNow($at);
            (new WarnOfPlan($this->shop->id))->handle(app(Tenant::class), app(OwnerSms::class));
            $this->enter();
        };
        $stops = fn (): ?string => Room::now()->stopsAt()?->setTimezone('Asia/Dhaka')->format('Y-m-d');
        $cancel = fn (int $many) => Order::query()->where('state', 'new')->orderBy('id')->limit($many)->get()->each(fn (Order $order) => app(MoveOrder::class)($order->id, OrderState::Cancelled, $order->version));

        $this->orders(4, '2027-03-02');
        $look('2027-03-03 04:00:00');
        $this->assertSame(['over', '2027-03-09', 1], [Room::now()->state(), $stops(), count($this->sms->sent)]);
        $cancel(2);
        $look('2027-03-04 04:00:00');
        $this->orders(2, '2027-03-12');
        $look('2027-03-12 08:00:00');
        $this->assertSame(['over', '2027-03-19', 2], [Room::now()->state(), $stops(), count($this->sms->sent)]);
        // Once in a month. The third time counts from the second word.
        $cancel(2);
        $look('2027-03-13 04:00:00');
        $this->orders(2, '2027-03-24');
        $look('2027-03-24 08:00:00');
        $this->assertSame('stopped', Room::now()->state());
    }

    public function test_opening_orders_anew_wins_no_time_while_there_are_too_many(): void
    {
        $this->orders(4, '2027-03-05');
        Carbon::setTestNow('2027-03-05 08:00:00');
        (new WarnOfPlan($this->shop->id))->handle(app(Tenant::class), app(OwnerSms::class));
        $this->enter();
        // New ones every day, so that a young order can stand where the number ends.
        $this->orders(3, '2027-03-11');
        Carbon::setTestNow('2027-03-12 03:00:00');
        $old = Order::query()->orderBy('id')->limit(3)->get();
        $old->each(fn (Order $order) => app(MoveOrder::class)($order->id, OrderState::Cancelled, $order->version));
        $this->assertSame(['over', 4], [Room::now()->state(), Room::now()->used]);
        foreach ($old as $order) {
            app(MoveOrder::class)($order->id, OrderState::New, $order->refresh()->version);
            $this->stamp($order, now()->toIso8601String());
        }
        Carbon::setTestNow('2027-03-12 11:00:00');
        $this->assertSame('stopped', Room::now()->state());
    }

    public function test_whoever_is_over_only_while_nobody_looks_is_seen(): void
    {
        // With the clock of the database, because it writes the moment down itself.
        Carbon::setTestNow();
        $all = array_map(fn () => $this->written(), range(1, 4));
        $this->assertSame(0, DB::table('plan_warnings')->count());
        $turn = function (OrderState $to) use ($all): void {
            app(MoveOrder::class)($all[0]->id, $to, $all[0]->refresh()->version);
        };
        $turn(OrderState::Cancelled);
        $turn(OrderState::New);
        $month = now('Asia/Dhaka')->format('Y-m').' start';
        $this->assertSame([['crossed', $month]], DB::table('plan_warnings')->get()->map(fn (object $row) => [$row->kind, $row->about])->all());

        // Six days of the same trick: under the number whenever we look, over it for the rest of the day.
        DB::table('plan_warnings')->update(['created_at' => now()->subDays(6)]);
        $turn(OrderState::Cancelled);
        $turn(OrderState::New);
        $this->assertSame(1, (int) round(now()->diffInDays(Room::now()->stopsAt())));
        // When we look it is under, and gets its one more week. The next time over is written down again.
        $turn(OrderState::Cancelled);
        (new WarnOfPlan($this->shop->id))->handle(app(Tenant::class), app(OwnerSms::class));
        $this->enter();
        $turn(OrderState::New);
        $this->assertSame(['crossed', 'crossed', 'under'], DB::table('plan_warnings')->orderBy('kind')->pluck('kind')->all());
        $this->assertTrue(DB::table('plan_warnings')->where('about', "$month 2")->exists());
        DB::table('plan_warnings')->where('about', "$month 2")->update(['created_at' => now()->subDays(8)]);
        $turn(OrderState::Cancelled);
        $this->assertSame([], $this->sms->sent);
        $turn(OrderState::New);
        $this->assertSame(['stopped', 'plan'], [Room::now()->state(), $this->refusal(fn () => $this->written())]);
    }

    public function test_an_order_of_last_month_that_is_opened_again_takes_a_place(): void
    {
        $this->orders(2, '2027-02-20');
        Order::query()->get()->each(fn (Order $order) => app(MoveOrder::class)($order->id, OrderState::Cancelled, $order->version));
        $this->orders(2, now()->format('Y-m-d'));
        $this->assertSame(2, Room::now()->used);
        foreach (Order::query()->where('state', 'cancelled')->get() as $order) {
            app(MoveOrder::class)($order->id, OrderState::New, $order->version);
            $this->stamp($order, now()->toIso8601String());
        }
        $this->assertSame(4, Room::now()->used);
    }

    public function test_paid_month_by_month_is_as_long_as_a_year(): void
    {
        $next = fn (int $months): string => (string) DB::selectOne("select until_day from plan_terms('khata', $months)")->until_day;
        foreach (['2027-01-30', '2027-01-29', '2027-01-14', '2028-01-30'] as $until) {
            $this->has('khata', $until);
            $year = $next(12);
            for ($i = 0; $i < 12; $i++) {
                $this->has('khata', $next(1));
            }
            $months = (string) DB::table('shop_plans')->value('until_day');
            $this->assertLessThanOrEqual(3, abs((int) Carbon::parse($year)->diffInDays($months)), "$until: $year, $months");
        }
        $this->has('khata', '2027-01-30');
        $this->assertSame('2027-02-28', $next(1));
        $this->has('khata', '2027-01-14');
        $this->assertSame('2027-02-14', $next(1));
    }

    /** The database stamps with its own clock, which knows nothing of the days of a test. */
    private function stamp(Order $order, string $moment): void
    {
        DB::statement('set constraints all immediate');
        DB::statement('alter table orders disable trigger user');
        DB::table('orders')->where('id', $order->id)->update(['counts_from' => $moment]);
        DB::statement('alter table orders enable trigger user');
        DB::statement('set constraints all deferred');
    }

    public function test_when_the_paid_time_ends_a_week_is_left(): void
    {
        $this->orders(5, '2027-03-02');
        $this->has('khata', '2027-03-19');
        $room = Room::now();
        $this->assertSame(['start', 'over', '2027-03-26T18:00:00+00:00'], [$room->plan, $room->state(), $room->stopsAt()?->utc()->toIso8601String()]);
        $this->has('khata', '2027-03-20');
        $this->assertSame(['khata', 'ending'], [Room::now()->plan, Room::now()->state()]);
        $this->has('khata', '2027-03-26');
        $this->assertSame('near', Room::now()->state());
        // A smaller plan taken today does not stop a shop for what it did under the bigger one.
        DB::statement("update plans set orders = 4 where code = 'khata'");
        $this->has('khata', '2027-06-01', '2027-03-20 06:00:00+00');
        $this->assertSame(['over', '2027-03-27T06:00:00+00:00'], [Room::now()->state(), Room::now()->stopsAt()?->utc()->toIso8601String()]);
        $this->has('boro', '2027-06-01');
        $this->assertSame([null, 'fine'], [Room::now()->most, Room::now()->state()]);
    }

    public function test_nobody_is_stopped_while_nobody_can_pay(): void
    {
        $this->orders(5, '2027-03-01');
        $this->assertTrue(Room::shut());
        foreach (['real', 'off'] as $driver) {
            config(['poshora.pay.driver' => $driver]);
            $this->assertFalse(Room::shut());
            $this->assertNull($this->refusal($this->fromThePage(...)));
        }
        $this->choose('khata', 1, 49900)->assertSessionHasErrors(['plan' => __('plans.refused.off')]);
        $this->get('/s/rongdhonu/plan')->assertInertia(fn (Page $page) => $page->where('ready', false)->where('plan', null));
    }

    public function test_paying_opens_the_shop_at_once(): void
    {
        $this->orders(4, '2027-03-01');
        $this->actingAs($this->owner)->get('/s/rongdhonu/orders')->assertInertia(fn (Page $page) => $page->where('plan.state', 'stopped'));
        $this->enter();
        $try = $this->pay('khata', 3, 149700);
        $bill = Bill::query()->sole();
        $this->assertSame(['paid', $try->id, 'Rongdhonu', 149700, 0], [$bill->state, $bill->try_id, $bill->to_name, $bill->amount, $bill->vat]);
        $this->assertNotNull($try->placed_at);
        $this->assertMatchesRegularExpression('/^P-20\d\d-00001$/D', (string) $bill->number);
        // The days are counted by the clock of the database.
        $first = Carbon::parse((string) DB::scalar("select (now() at time zone 'Asia/Dhaka')::date"));
        $this->assertSame([$first->toDateString(), $first->copy()->addMonthsNoOverflow(3)->subDay()->toDateString()], [$bill->from_day, $bill->until_day]);
        DB::statement('update shop_plans set until_day = ?', ['2027-06-19']);
        $this->assertSame(['khata', 6], [Room::now()->plan, Room::now()->most]);
        $this->assertFalse(Room::shut());
        $this->assertNull($this->refusal($this->fromThePage(...)));
        $this->get('/s/rongdhonu/plan')->assertInertia(fn (Page $page) => $page->where('now.plan', 'khata')->where('bills.0.number', $bill->number)->where('open', null)->count('terms', 12));
        $this->get("/s/rongdhonu/plan/bills/$bill->id")->assertInertia(fn (Page $page) => $page->component('plans/bill')->where('bill.trx', $try->trx_id)->where('bill.amount', 149700));
    }

    public function test_days_that_were_a_gift_are_not_money(): void
    {
        $this->has('boro', '2099-01-01');
        $this->assertSame(0, (int) DB::selectOne("select * from plan_terms('khata', 1)")->carried);
        $this->pay('boro', 1, 249900);
        $this->assertSame('2099-01-02', Bill::query()->sole()->from_day);
    }

    public function test_the_buyer_is_told_before_typing(): void
    {
        $this->orders(4, '2027-03-01');
        $cookie = ['bag' => $this->saree->id.'x1'];
        $this->withUnencryptedCookies($cookie)->get('http://rongdhonu.poshora.test/checkout')->assertOk()->assertSee(__('shopfront.shut', locale: 'bn'));
        $this->get('http://rongdhonu.poshora.test/products')->assertOk()->assertDontSee(__('shopfront.shut', locale: 'bn'));
        $this->enter();
        $this->assertTrue(Room::shut());
    }

    public function test_the_owner_hears_of_it_once(): void
    {
        /** @return list<array{phone: string, text: string}> */
        $sent = fn (): array => $this->sms->sent;
        $warn = function (): void {
            (new WarnOfPlan($this->shop->id))->handle(app(Tenant::class), app(OwnerSms::class));
            (new WarnOfPlan($this->shop->id))->handle(app(Tenant::class), app(OwnerSms::class));
            $this->enter();
        };
        $warn();
        $this->assertSame([], $sent());
        $this->has('khata', '2027-03-24');
        $warn();
        $this->assertCount(1, $sent());
        $this->assertStringContainsString('24/3', implode(array_column($sent(), 'text')));
        $this->has('khata', '2027-03-01');
        $this->orders(4, '2027-03-14');
        $warn();
        $this->assertCount(2, $sent());
        Carbon::setTestNow('2027-03-22 12:00:00');
        $warn();
        $this->assertCount(3, $sent());
        $this->assertSame([$this->owner->phone], array_values(array_unique(array_column($sent(), 'phone'))));
        // A bigger plan in the same month has its own number, so it has its own word too.
        $this->has('khata', '2027-04-30', '2027-03-22');
        $this->orders(3, '2027-03-22');
        $warn();
        $this->assertCount(4, $sent());
        $this->assertStringNotContainsString('sms.plan', implode(array_column($sent(), 'text')));
    }

    public function test_an_old_bill_does_not_keep_an_old_price(): void
    {
        $key = (string) Str::uuid();
        $link = (string) $this->choose('khata', 12, 598800, $key)->assertRedirectContains('/practice-pay/')->headers->get('Location');
        $back = (string) $this->post($link, ['end' => 'paid'])->headers->get('Location');
        $this->enter();
        DB::table('plans')->where('code', 'khata')->update(['price' => 59900]);

        // The page at bKash was open all the time. Nothing is taken.
        $this->get($back)->assertRedirect('/s/rongdhonu/plan');
        $this->enter();
        $this->assertSame([0, 0], [PayTry::query()->whereIn('state', ['paid', 'paying', 'unsure'])->count(), DB::table('shop_plans')->count()]);
        // The bill of that day is no way around the new price either, and a wrong sum leaves no bill behind.
        $this->choose('khata', 12, 598800, $key)->assertSessionHasErrors(['plan' => __('plans.changed')]);
        $bills = Bill::query()->count();
        $this->choose('khata', 12, 598800)->assertSessionHasErrors(['plan' => __('plans.changed')]);
        $this->assertSame($bills, Bill::query()->count());
        $this->choose('khata', 12, 718800)->assertRedirectContains('/practice-pay/');
    }
}
