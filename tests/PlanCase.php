<?php

namespace Tests;

use App\Modules\Accounts\Models\User;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Actions\PlaceOrder;
use App\Modules\Orders\Actions\WriteOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\OrderRefused;
use App\Modules\Orders\StaffOrder;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Tenancy\Tenant;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Page;
use Symfony\Component\HttpFoundation\Response;

abstract class PlanCase extends TestCase
{
    protected User $owner;

    protected Shop $shop;

    protected Variant $saree;

    /** Which role of the database the test works with. */
    protected function rights(): void {}

    protected function setUp(): void
    {
        parent::setUp();
        $this->rights();
        // The middle of a month, so that a week more is still the same month.
        Carbon::setTestNow('2027-03-20 12:00:00');
        Queue::fake();
        $this->owner = $this->person();
        $this->shop = $this->shop($this->owner);
        $this->enter();
        $this->shop->update(['status' => 'live']);
        ShopFront::mine()->update(['delivery_dhaka' => 7000, 'delivery_outside' => 13000]);
        $this->saree = Variant::query()->create(['product_id' => Product::query()->create(['name' => 'Red saree', 'status' => 'live'])->id, 'price' => 50000]);
        app(StockBook::class)->move($this->saree->id, Kind::Opening, 50);
    }

    protected function enter(): void
    {
        app('url')->setRequest(Request::create((string) config('app.url')));
        app(Tenant::class)->actAs($this->owner->id);
        app(Tenant::class)->enter($this->shop);
    }

    protected function written(string $source = 'hand'): Order
    {
        // @phpstan-ignore argument.type (more ways than this one need)
        return app(WriteOrder::class)->take(new StaffOrder(new Buyer('Labonee', '+8801819336200', 'House 14', 'dhaka'), Basket::of([$this->saree->id => 1]), 7000, 0, 57000), $source, (string) Str::uuid())->refresh();
    }

    protected function fromThePage(): Order
    {
        return app(PlaceOrder::class)(Basket::of([$this->saree->id => 1]), new Buyer('Labonee', '+8801819336200', 'House 14', 'dhaka'), (string) Str::uuid(), 57000);
    }

    /** Orders written on a day of this test's month. */
    protected function orders(int $many, string $day): void
    {
        // All of them first: once there are too many on an old day, no new one can be written.
        $all = array_map(fn () => $this->written(), range(1, $many));
        array_map(fn (Order $order) => $this->at($order, $day), $all);
    }

    protected function at(Order $order, string $day): void
    {
        DB::statement('set constraints all immediate');
        DB::statement('alter table orders disable trigger user');
        DB::table('orders')->where('id', $order->id)->update(['created_at' => "$day 10:00+06"]);
        DB::statement('alter table orders enable trigger user');
        DB::statement('set constraints all deferred');
    }

    protected function has(string $plan, string $until, string $since = '2027-01-01'): void
    {
        DB::statement('insert into shop_plans (shop_id, plan, until_day, since) values (?, ?, ?, ?) on conflict (shop_id) do update set plan = excluded.plan, until_day = excluded.until_day, since = excluded.since', [$this->shop->id, $plan, $until, $since]);
    }

    protected function refusal(callable $work): ?string
    {
        try {
            $work();

            return null;
        } catch (OrderRefused $e) {
            return $e->reason;
        }
    }

    /** @param Closure(): mixed $work */
    protected function code(Closure $work): string
    {
        try {
            DB::transaction($work);

            return '';
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }
    }

    /** @return TestResponse<Response> */
    protected function choose(string $plan, int $months, int $seen, ?string $key = null, ?User $who = null): TestResponse
    {
        $answer = $this->actingAs($who ?? $this->owner)->from('/s/rongdhonu/plan')->post('/s/rongdhonu/plan', ['key' => $key ?? (string) Str::uuid(), 'plan' => $plan, 'months' => $months, 'seen' => $seen]);
        $this->enter();

        return $answer;
    }

    protected function pay(string $plan, int $months, int $seen, string $end = 'paid'): PayTry
    {
        $link = (string) $this->choose($plan, $months, $seen)->assertRedirectContains('/practice-pay/')->headers->get('Location');
        $this->get($link)->assertOk()->assertInertia(fn (Page $page) => $page->component('plans/practice')->where('amount', $seen));
        $back = (string) $this->post($link, ['end' => $end])->headers->get('Location');
        $this->assertStringContainsString('/s/rongdhonu/plan/back/P', $back);
        $this->get($back)->assertRedirect('/s/rongdhonu/plan');
        $this->enter();

        return PayTry::query()->whereNotNull('bill_id')->orderByDesc('id')->firstOrFail();
    }
}
