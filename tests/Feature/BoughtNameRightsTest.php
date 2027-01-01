<?php

namespace Tests\Feature;

use App\Modules\Names\Models\BoughtName;
use App\Modules\Plans\Models\Bill;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\PlanCase;

/** What the website itself can do to a name, with the rights that it has. */
final class BoughtNameRightsTest extends PlanCase
{
    public function test_the_website_cannot_give_itself_a_name(): void
    {
        Carbon::setTestNow();
        $link = (string) $this->actingAs($this->owner)->post('/s/rongdhonu/address/buy', ['key' => (string) Str::uuid(), 'wanted' => 'rongdhonu.com', 'seen' => 169000, 'kind' => 'company', 'name' => 'Labonee Akter', 'company' => 'Rongdhonu Ltd.',
            'mail' => 'labonee@example.com', 'phone' => '01819336200', 'address' => 'House 14', 'city' => 'Dhaka', 'postcode' => '1216'])->assertSessionHasNoErrors()->headers->get('Location');
        $this->enter();
        $name = BoughtName::query()->sole();
        // Not paid, so there is nothing to get and nothing to give back.
        $this->assertSame('PS404', $this->code(fn () => DB::select("select name_got(?, '2039-01-01')", [$name->id])));
        $this->assertSame('PS404', $this->code(fn () => DB::select("select name_not_got(?, 'taken')", [$name->id])));

        $this->get((string) $this->post($link, ['end' => 'paid'])->headers->get('Location'));
        $this->enter();
        $this->assertSame('waiting', $name->refresh()->state);
        foreach (["state = 'ours'", "until_day = '2030-01-01'", "name = 'x.com'", 'renew_bill_id = 1', "holder = '{}'", 'paid_at = null', 'bought_at = now()'] as $change) {
            $this->assertSame('42501', $this->code(fn () => DB::statement("update bought_names set $change")), $change);
        }
        $this->assertSame('42501', $this->code(fn () => DB::statement('delete from bought_names')));
        $this->assertSame('42501', $this->code(fn () => DB::statement('update name_endings set first = 1')));
        $this->assertSame('42501', $this->code(fn () => DB::select('select name_paid(?)', [$name->bill_id])));
        // A bill that is paid, or one for a plan, is no wish for a name.
        $plan = Bill::query()->create(['once_key' => (string) Str::uuid(), 'plan' => 'khata', 'months' => 1]);
        foreach ([$name->bill_id, $plan->id] as $bill) {
            $this->assertNotSame('', $this->code(fn () => DB::insert("insert into bought_names (shop_id, name, holder, bill_id) values (?, 'x.com', '{}', ?)", [$this->shop->id, $bill])));
        }
        // The price is ours to say, and only for endings that we sell.
        $this->assertSame(169000, Bill::query()->create(['once_key' => (string) Str::uuid(), 'what' => 'name', 'name' => 'cheap.com', 'price' => 1])->refresh()->amount);
        $this->assertNotSame('', $this->code(fn () => Bill::query()->create(['once_key' => (string) Str::uuid(), 'what' => 'name', 'name' => 'x.bank'])));
        $this->assertNotSame('', $this->code(fn () => Bill::query()->create(['once_key' => (string) Str::uuid(), 'what' => 'name', 'name' => 'a b.com'])));
    }
}
