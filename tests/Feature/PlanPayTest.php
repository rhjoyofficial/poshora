<?php

namespace Tests\Feature;

use App\Modules\Orders\Buyer;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Actions\SettleTry;
use App\Modules\Payments\Contracts\PayDoor;
use App\Modules\Payments\Jobs\AskTry;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Plans\Models\Bill;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Page;
use Tests\PlanCase;

/** What a shop pays us, with the rights that the website has. */
final class PlanPayTest extends PlanCase
{
    public function test_the_same_plan_goes_on_and_another_takes_over_what_is_left(): void
    {
        $day = fn (string $plus): string => (string) DB::scalar("select ((now() at time zone 'Asia/Dhaka')::date + interval '$plus')::date");
        $this->pay('khata', 1, 49900);
        $end = $day('1 month -1 day');
        $this->pay('khata', 1, 49900);
        $second = Bill::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame([Carbon::parse($end)->addDay()->toDateString(), 0], [$second->from_day, $second->carried]);
        $until = (string) DB::table('shop_plans')->value('until_day');
        $this->assertSame($second->until_day, $until);

        // Nothing of the two months is used yet, so all of the 998 taka become days of the bigger plan.
        $terms = DB::selectOne("select * from plan_terms('karbar', 1)");
        $this->assertSame(99800, (int) $terms->carried);
        $this->pay('karbar', 1, 99900);
        $third = Bill::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame([$day('0 days'), 99800, Carbon::parse($day('1 month'))->addDays(28)->toDateString()], [$third->from_day, $third->carried, $third->until_day]);
        $this->assertSame(2, Bill::query()->whereNotNull('ended_on')->count());
        // Back again at once: the money is still the same, and is not counted twice.
        $this->assertSame(199700, (int) DB::selectOne("select * from plan_terms('khata', 1)")->carried);
        $this->assertSame(['00001', '00002', '00003'], Bill::query()->orderBy('id')->pluck('number')->map(fn (?string $number) => substr((string) $number, -5))->all());
    }

    public function test_a_payment_without_an_answer_blocks_a_second_one(): void
    {
        $try = $this->pay('khata', 1, 49900, 'late');
        $this->assertSame(['unsure', 0], [$try->state, DB::table('shop_plans')->count()]);
        $this->choose('karbar', 1, 99900)->assertSessionHasErrors(['plan' => __('plans.refused.open')]);
        $this->get('/s/rongdhonu/plan')->assertInertia(fn (Page $page) => $page->where('open.amount', 49900)->where('bills', []));
        $this->enter();
        // It is ours to look at, not the seller's.
        $this->assertSame(0, PayTry::forAPerson()->count());
        $ask = fn () => (new AskTry($this->shop->id, $try->id))->handle(app(Tenant::class), app(PayDoor::class), app(SettleTry::class));
        $ask();
        $ask();
        $this->enter();
        $this->assertSame(['paid', 'khata', 1], [$try->refresh()->state, DB::table('shop_plans')->value('plan'), Bill::query()->where('state', 'paid')->count()]);
        // An abandoned one takes no number.
        $this->pay('khata', 1, 49900, 'leave');
        $this->pay('khata', 1, 49900, 'broke');
        $this->pay('khata', 1, 49900);
        $this->assertSame('00002', substr((string) Bill::query()->orderByDesc('id')->value('number'), -5));
    }

    public function test_what_does_not_fit_is_not_begun(): void
    {
        $manager = $this->person('+8801712000003', 'Mina');
        $this->seat($this->shop, $manager, Role::Manager);
        $this->choose('khata', 1, 49900, who: $manager)->assertForbidden();
        $this->actingAs($manager)->get('/s/rongdhonu/plan')->assertForbidden();
        $this->enter();
        $this->choose('khata', 1, 100)->assertSessionHasErrors(['plan' => __('plans.changed')]);
        $this->choose('start', 1, 0)->assertSessionHasErrors('plan');
        $this->choose('khata', 2, 99800)->assertSessionHasErrors('months');
        $this->assertSame(0, PayTry::query()->count());
        // Pressed twice: one bill and one page.
        $key = (string) Str::uuid();
        $first = $this->choose('khata', 1, 49900, $key)->headers->get('Location');
        $this->assertSame($first, $this->choose('khata', 1, 49900, strtoupper($key))->headers->get('Location'));
        $this->choose('karbar', 1, 99900, $key)->assertSessionHasErrors(['plan' => __('plans.changed')]);
        $try = PayTry::query()->sole();
        $this->get("/s/rongdhonu/plan/back/$try->invoice?paymentID=OTHER&status=success")->assertRedirect('/s/rongdhonu/plan');
        // Not in the address of a buyer either, and not in another shop.
        $this->get("http://rongdhonu.poshora.test/pay/$try->invoice?status=success")->assertNotFound();
        $other = $this->person('+8801712000002', 'Karim');
        $this->shop($other, 'karim-store');
        app('url')->setRequest(Request::create((string) config('app.url')));
        $this->actingAs($other)->get("/s/karim-store/plan/back/$try->invoice?status=success")->assertNotFound();
        $this->enter();
        $this->assertSame('made', $try->refresh()->state);
        $this->actingAs($other)->get("/s/karim-store/plan/bills/$try->bill_id")->assertNotFound();
    }

    public function test_the_database_gives_nothing_away(): void
    {
        $bill = Bill::query()->create(['once_key' => Str::uuid(), 'plan' => 'boro', 'months' => 12])->refresh();
        $this->assertSame([249900, 2998800, 'open'], [$bill->price, $bill->amount, $bill->state]);
        // Whatever is put into a new bill, it is an open one at our price.
        DB::table('bills')->insert(['shop_id' => $this->shop->id, 'once_key' => Str::uuid(), 'plan' => 'khata', 'months' => 1, 'price' => 1, 'amount' => 1, 'carried' => 99999999]);
        $cheap = Bill::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame([49900, 49900, 0], [$cheap->price, $cheap->amount, $cheap->carried]);
        $try = PayTry::query()->create(['bill_id' => $bill->id, 'invoice' => 'P1', 'once_key' => Str::uuid(), 'amount' => 100]);
        $this->assertSame('PS009', $this->code(fn () => DB::select('select settle_bill(?)', [$try->id])));
        $try->update(['state' => 'paying', 'payment_id' => 'x', 'tried_at' => now()]);
        $try->update(['state' => 'paid', 'trx_id' => 'x', 'paid_at' => now()]);
        // Paid, but not this sum.
        $this->assertSame('PS009', $this->code(fn () => DB::select('select settle_bill(?)', [$try->refresh()->id])));
        $this->assertSame('PS404', $this->code(fn () => DB::select('select settle_bill(999999999)')));
        // A try names one thing: an order with an account, or a bill without one.
        $this->assertSame('23514', $this->code(fn () => PayTry::query()->create(['invoice' => 'P2', 'once_key' => Str::uuid(), 'amount' => 100])));
        foreach (['bills' => 'UPDATE', 'shop_plans' => 'INSERT', 'plans' => 'UPDATE', 'bill_numbers' => 'SELECT'] as $table => $right) {
            $this->assertFalse(DB::scalar("select has_table_privilege('poshora_app', ?, ?)", [$table, $right]), "$table $right");
        }
        $this->assertSame(0, (int) DB::scalar("select count(*) from information_schema.column_privileges where grantee = 'poshora_app' and table_name in ('bills', 'shop_plans', 'plans') and privilege_type = 'UPDATE'"));
    }
}
