<?php

namespace Tests\Feature;

use App\Modules\Balance\Wallet;
use App\Modules\Domains\Contracts\DomainHost;
use App\Modules\Domains\Models\Domain;
use App\Modules\Messages\OwnerSms;
use App\Modules\Names\Contracts\NameSeller;
use App\Modules\Names\Jobs\GetName;
use App\Modules\Names\Jobs\TellOfName;
use App\Modules\Names\Models\BoughtName;
use App\Modules\Names\Names;
use App\Modules\Names\Outside\PracticeSeller;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Plans\Models\Bill;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Page;
use Symfony\Component\HttpFoundation\Response;
use Tests\FakeDomainHost;
use Tests\PlanCase;

/** A name of its own that a shop buys from us. Money comes first here, so every way to lose it is walked. */
final class BoughtNameTest extends PlanCase
{
    private const HOLDER = ['kind' => 'person', 'name' => 'Labonee Akter', 'company' => '', 'mail' => 'labonee@example.com', 'phone' => '01819336200', 'address' => 'House 14, Road 3', 'city' => 'Dhaka', 'postcode' => '1216'];

    /** @var list<string> */
    protected array $connectionsToTransact = ['owner'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(DomainHost::class, new FakeDomainHost);
        // The database writes the days of a name, and it knows only the true clock.
        Carbon::setTestNow();
    }

    protected function rights(): void
    {
        config(['database.default' => 'owner']);
    }

    private function day(int $plus): string
    {
        return now('Asia/Dhaka')->addDays($plus)->toDateString();
    }

    /**
     * @param  array<string, mixed>  $other
     * @return TestResponse<Response>
     */
    private function ask(string $name, array $other = [], int $seen = 169000): TestResponse
    {
        $answer = $this->actingAs($this->owner)->from("/s/{$this->shop->slug}/address/buy")->post("/s/{$this->shop->slug}/address/buy", ['key' => (string) Str::uuid(), 'wanted' => $name, 'seen' => $seen, ...self::HOLDER, ...$other]);
        $this->enter();

        return $answer;
    }

    /** @param TestResponse<Response> $answer */
    private function paid(TestResponse $answer, string $end = 'paid'): void
    {
        $link = (string) $answer->assertSessionHasNoErrors()->assertRedirectContains('/practice-pay/')->headers->get('Location');
        $back = (string) $this->post($link, ['end' => $end])->headers->get('Location');
        $this->get($back)->assertRedirect("/s/{$this->shop->slug}/address");
        $this->enter();
    }

    /** As if a minute had gone by for the limit of presses. */
    private function calm(): void
    {
        cache()->forget(md5('looks'.$this->owner->id));
        cache()->forget(md5('looks'.$this->owner->id).':timer');
    }

    private function work(): BoughtName
    {
        foreach (DB::select('select * from names_due(50)') as $row) {
            (new GetName((int) $row->shop_id, (int) $row->id))->handle(app(Tenant::class), app(NameSeller::class), app(AuditLog::class), app(OwnerSms::class));
        }
        $this->enter();

        return BoughtName::query()->orderByDesc('id')->firstOrFail();
    }

    private function owned(string $name = 'rongdhonu.com', int $days = 365): BoughtName
    {
        $this->paid($this->ask($name));
        $this->work();
        $until = $this->day($days);
        DB::statement('update bought_names set until_day = ? where name = ?', [$until, $name]);
        PracticeSeller::put($name, ['until' => $until] + (PracticeSeller::kept($name) ?? $this->fail()));

        return BoughtName::mine()->sole();
    }

    public function test_a_name_is_looked_for_paid_bought_and_opens_the_shop(): void
    {
        $this->actingAs($this->owner)->get('/s/rongdhonu/address')->assertInertia(fn (Page $page) => $page->where('sells', true)->where('bought', null));
        $this->get('/s/rongdhonu/address/buy?name=Www.Rongdhonu.SHOP')->assertInertia(fn (Page $page) => $page->component('shops/buy-name')
            ->has('found', 7)->where('found.0', ['name' => 'rongdhonu.shop', 'first' => 59000, 'later' => 499000, 'free' => true]));
        $this->enter();

        $this->paid($this->ask('rongdhonu.com'));
        $this->assertSame(['waiting', null], [BoughtName::query()->sole()->state, BoughtName::query()->sole()->until_day]);
        $bill = Bill::query()->sole();
        $this->assertSame(['paid', 'name', 'rongdhonu.com', 169000], [$bill->state, $bill->what, $bill->name, $bill->amount]);
        $this->assertSame(0, DB::table('wallet_moves')->where('kind', 'paid_in')->count());

        $name = $this->work();
        $this->assertSame(['ours', now()->addYear()->toDateString(), null], [$name->state, $name->until_day?->toDateString(), $name->next_try_at]);
        $domain = Domain::query()->sole();
        $this->assertSame(['www.rongdhonu.com', 'rongdhonu.com', 'live'], [$domain->host, $domain->bare, $domain->state]);
        $this->assertStringContainsString('rongdhonu.com', end($this->sms->sent)['text'] ?? '');
        // Nothing is left to do, and nothing is bought again.
        $this->assertSame([], DB::select('select * from names_due(50)'));
        $this->get('/s/rongdhonu/address')->assertInertia(fn (Page $page) => $page->where('bought.state', 'ours')->where('bought.holder', 'Labonee Akter')->where('bought.confirm', true)->where('bought.renew', null)->where('bought.moves', false)
            ->where('domain.records', [])->has('bills', 1)->where('sells', true));
        $this->get("/s/rongdhonu/plan/bills/$bill->id")->assertInertia(fn (Page $page) => $page->where('bill.name', 'rongdhonu.com'));
        $this->get('/s/rongdhonu/address/buy')->assertRedirect('/s/rongdhonu/address');
        $this->get('http://www.rongdhonu.com/')->assertOk()->assertSee('Rongdhonu');
    }

    public function test_an_answer_that_was_lost_does_not_buy_the_name_twice(): void
    {
        $this->paid($this->ask('lostshop.com', ['postcode' => '১২১৬']));
        $this->assertSame('1216', BoughtName::query()->sole()->holder['postcode']);
        $name = $this->work();
        $this->assertSame(['waiting', 1], [$name->state, $name->tries]);
        $this->assertNotNull(PracticeSeller::kept('lostshop.com'));
        $this->assertCount(0, $this->sms->sent);
        // Not before its time.
        $this->assertSame('waiting', $this->work()->state);
        DB::statement("update bought_names set next_try_at = now() - interval '1 second'");
        $this->assertSame('ours', $this->work()->state);
        $this->assertSame(now()->addYear()->toDateString(), PracticeSeller::kept('lostshop.com')['until']);
        $this->assertSame(0, DB::table('wallet_moves')->where('kind', 'paid_in')->count());
    }

    public function test_what_cannot_be_bought_comes_back_once_and_as_own_money(): void
    {
        $this->paid($this->ask('refusedshop.com'));
        $name = $this->work();
        $this->assertSame(['no', 'holder', []], [$name->state, $name->why, $name->holder]);
        $this->assertSame(169000, Wallet::paidLeft());
        $this->assertStringContainsString('1,690 ', end($this->sms->sent)['text'] ?? '');
        $this->assertSame('PS404', $this->code(fn () => DB::select("select name_not_got(?, 'holder')", [$name->id])));
        $this->assertSame('PS404', $this->code(fn () => DB::select("select name_got(?, '2039-01-01')", [$name->id])));
        $this->assertSame(169000, Wallet::paidLeft());
        $this->actingAs($this->owner)->get('/s/rongdhonu/address')->assertInertia(fn (Page $page) => $page->where('not', 'refusedshop.com')->where('bought', null));
        $this->get('/s/rongdhonu/balance')->assertInertia(fn (Page $page) => $page->where('moves.0.of_name', true)->where('moves.0.amount', 169000));
        $this->enter();

        // No clear answer for a whole day: then the money is not kept any longer.
        $this->paid($this->ask('nevershop.com'));
        $this->assertSame(['waiting', 1], [$this->work()->state, BoughtName::mine()->value('tries')]);
        DB::statement("update bought_names set next_try_at = now() - interval '1 second', paid_at = now() - interval '100 days' where state = 'waiting'");
        $this->assertSame('no', $this->work()->state);
        $this->assertSame(338000, Wallet::paidLeft());
    }

    public function test_one_name_goes_to_one_shop_even_if_two_pay(): void
    {
        $first = $this->ask('twoshops.com');
        $mine = $this->shop;
        $this->shop = $this->shop($this->owner, 'nokshi');
        $this->enter();
        $second = $this->ask('twoshops.com');
        $this->paid($second);
        $this->assertSame('waiting', BoughtName::query()->sole()->state);
        $this->shop = $mine;
        $this->enter();
        // Known already, so the money is not even taken.
        $this->paid($first);
        $this->assertSame(['open', 'asked'], [Bill::query()->sole()->state, BoughtName::query()->sole()->state]);
        $this->assertSame('failed', DB::table('pay_tries')->where('shop_id', $mine->id)->value('state'));

        // And if it was taken in the same moment, it goes to the balance.
        $again = PayTry::query()->create(['bill_id' => Bill::query()->sole()->id, 'invoice' => 'PTWICE', 'once_key' => (string) Str::uuid(), 'amount' => 169000]);
        $again->update(['state' => 'paying', 'payment_id' => 'twice', 'tried_at' => now()]);
        $again->update(['state' => 'paid', 'trx_id' => 'TWICE', 'paid_at' => now()]);
        DB::select('select settle_bill(?)', [$again->id]);
        $this->assertSame(['no', 169000], [BoughtName::query()->sole()->state, Wallet::paidLeft()]);
    }

    public function test_a_second_name_for_the_same_shop_is_not_paid(): void
    {
        $late = $this->ask('secondname.com');
        $this->owned();
        $this->paid($late);
        $this->assertSame(1, Bill::query()->where('state', 'paid')->count());
        $this->assertSame('rongdhonu.com', BoughtName::mine()->sole()->name);
    }

    public function test_what_does_not_fit_is_not_begun(): void
    {
        foreach ([[['name' => 'Labonee'], 'name'], [['name' => 'লাবণী আক্তার'], 'name'], [['mail' => 'nothing'], 'mail'], [['address' => 'মিরপুর'], 'address'], [['postcode' => '12'], 'postcode'], [['phone' => '123'], 'phone'], [['kind' => 'company'], 'company'], [['kind' => 'we'], 'kind']] as [$words, $field]) {
            $this->calm();
            $this->ask('rongdhonu.com', $words)->assertSessionHasErrors($field);
        }
        foreach (['takenshop.com' => 169000, 'dearshop.com' => 169000, 'rongdhonu.bd' => 169000, 'rongdhonu' => 169000, '-a.com' => 169000, 'xn--a.com' => 169000, 'a.b.com' => 169000, 'rongdhonu.com' => 100, 'rongdhonu.shop' => 169000] as $name => $seen) {
            $this->calm();
            $this->ask($name, [], $seen)->assertSessionHasErrors('wanted');
        }
        $this->assertSame([0, 0], [Bill::query()->count(), BoughtName::query()->count()]);

        $manager = $this->person('+8801712000003', 'Mina');
        $this->seat($this->shop, $manager, Role::Manager);
        foreach (['address/buy', 'address/name/renew', 'address/name/connect', 'address/name/code'] as $way) {
            $this->actingAs($manager)->post("/s/rongdhonu/$way")->assertForbidden();
        }
        $this->actingAs($manager)->get('/s/rongdhonu/address/buy')->assertForbidden();
        config(['poshora.names.driver' => 'off']);
        $this->actingAs($this->owner)->get('/s/rongdhonu/address/buy')->assertNotFound();
        $this->get('/s/rongdhonu/address')->assertInertia(fn (Page $page) => $page->where('sells', false));
    }

    public function test_another_year_is_paid_by_hand_and_bought_once(): void
    {
        $name = $this->owned(days: 200);
        $renew = fn (int $seen = 169000) => tap($this->actingAs($this->owner)->from('/s/rongdhonu/address')->post('/s/rongdhonu/address/name/renew', ['key' => (string) Str::uuid(), 'seen' => $seen]), fn () => $this->enter());
        $renew()->assertSessionHasErrors('wanted');

        DB::statement("update bought_names set until_day = '{$this->day(20)}'");
        PracticeSeller::put('rongdhonu.com', ['until' => $this->day(20)] + (PracticeSeller::kept('rongdhonu.com') ?? $this->fail()));
        $renew(1)->assertSessionHasErrors('wanted');
        $this->paid($renew());
        $this->assertNotNull($name->refresh()->renew_bill_id);
        $this->assertSame(Carbon::parse($this->day(20))->addYear()->toDateString(), $this->work()->until_day?->toDateString());
        $this->assertSame([null, 2], [$name->refresh()->renew_bill_id, Bill::query()->where('state', 'paid')->count()]);

        // The answer gets lost after the year was added.
        DB::statement("update bought_names set until_day = '{$this->day(20)}', name = 'lostyear.com'");
        PracticeSeller::put('lostyear.com', ['until' => $this->day(20), 'holder' => 'Labonee', 'target' => null, 'ip' => null]);
        $this->calm();
        $this->paid($renew());
        $this->assertSame(1, $this->work()->tries);
        DB::statement("update bought_names set next_try_at = now() - interval '1 second'");
        $this->assertSame(Carbon::parse($this->day(20))->addYear()->toDateString(), $this->work()->until_day?->toDateString());
        $this->assertSame(Carbon::parse($this->day(20))->addYear()->toDateString(), (PracticeSeller::kept('lostyear.com') ?? $this->fail())['until']);

        // It is not with us any more, so the money comes back and the name stays as it was.
        DB::statement("update bought_names set until_day = '{$this->day(20)}', name = 'awayname.com'");
        $this->calm();
        $this->paid($renew());
        $this->assertSame(['ours', 'taken', null], [$this->work()->state, $name->refresh()->why, $name->renew_bill_id]);
        $this->assertSame(169000, Wallet::paidLeft());
    }

    public function test_the_owner_hears_of_the_end_in_time_and_once(): void
    {
        $name = $this->owned(days: 300);
        $this->sms->sent = [];
        // The day of the database, not the fake one.
        $today = Carbon::parse((string) DB::scalar("select (now() at time zone 'Asia/Dhaka')::date"));
        $said = [];
        foreach ([60, 45, 44, 31, 30, 14, 13, 5, 1, 0, -1, -2, -26] as $left) {
            DB::statement('update bought_names set until_day = ?', [$today->copy()->addDays($left)->toDateString()]);
            foreach (DB::select('select * from names_to_tell()') as $row) {
                $said[$left] = (int) $row->step;
                (new TellOfName($this->shop->id, $name->id, (int) $row->step))->handle(app(Tenant::class), app(NameSeller::class), app(OwnerSms::class));
                $this->enter();
            }
        }
        $this->assertSame([45 => 45, 30 => 30, 14 => 14, 5 => 5, 1 => 1, 0 => 0], $said);
        $this->assertCount(6, $this->sms->sent);

        DB::statement('update bought_names set until_day = ?', [$today->copy()->subDays(31)->toDateString()]);
        DB::select('select forget_names()');
        $this->assertSame(['gone', 'ended', []], [$name->refresh()->state, $name->why, $name->holder]);
    }

    public function test_a_name_that_was_moved_away_is_not_ours_any_more(): void
    {
        $name = $this->owned();
        DB::statement("update bought_names set until_day = (now() at time zone 'Asia/Dhaka')::date + 20");
        cache()->forget('practice-name:rongdhonu.com');
        $this->sms->sent = [];
        (new TellOfName($this->shop->id, $name->id, 30))->handle(app(Tenant::class), app(NameSeller::class), app(OwnerSms::class));
        $this->enter();
        $this->assertSame(['gone', 'moved', 0], [$name->refresh()->state, $name->why, count($this->sms->sent)]);
    }

    public function test_the_code_for_moving_is_for_the_owner_with_a_fresh_proof(): void
    {
        $this->owned();
        $code = fn () => $this->actingAs($this->owner)->from('/s/rongdhonu/address')->post('/s/rongdhonu/address/name/code');
        $code()->assertRedirect('/me/security');
        $this->withKey($this->owner);
        $code()->assertRedirect('/prove');
        $this->withSession(['proved_at' => now()->getTimestamp()]);
        // Too new to be moved.
        $code()->assertNotFound();
        DB::statement("update bought_names set bought_at = now() - interval '61 days'");
        $this->sms->sent = [];
        $code()->assertSessionHasNoErrors()->assertRedirect('/s/rongdhonu/address')->assertSessionHas('name_code');
        $this->get('/s/rongdhonu/address')->assertInertia(fn (Page $page) => $page->where('code', fn (string $code) => str_starts_with($code, 'practice-')));
        $this->get('/s/rongdhonu/address')->assertInertia(fn (Page $page) => $page->where('code', null));
        $this->enter();
        $this->assertCount(1, $this->sms->sent);
        $this->assertSame(1, DB::table('audit_entries')->where('action', 'name.code_shown')->count());
        $this->assertStringNotContainsString('practice-', (string) DB::table('audit_entries')->get()->toJson());
    }

    public function test_a_name_can_be_taken_off_the_shop_and_put_back(): void
    {
        $this->owned();
        $this->calm();
        $this->actingAs($this->owner)->from('/s/rongdhonu/address')->post('/s/rongdhonu/address/name/connect')->assertSessionHasErrors('wanted');
        $this->delete('/s/rongdhonu/address')->assertSessionHasNoErrors();
        $this->post('/s/rongdhonu/address/name/connect')->assertSessionHasNoErrors();
        $this->enter();
        $this->assertSame(0, Domain::query()->count());
        $this->work();
        $this->assertSame('live', Domain::query()->sole()->state);
    }

    public function test_names_are_read_as_people_type_them(): void
    {
        foreach (['Amar Dokan' => ['amardokan', null], 'https://www.amar-dokan.com/x' => ['amar-dokan', 'com'], ' amardokan.xyz ' => ['amardokan', 'xyz'], 'amardokan.com.bd' => ['amardokan', null], 'আমার' => null, '-x' => null, 'xn--abc' => null, '' => null, '..' => null] as $typed => $read) {
            $this->assertSame($read, Names::read($typed), $typed);
        }
    }

    public function test_wishes_that_nobody_paid_are_forgotten(): void
    {
        $this->ask('rongdhonu.com');
        DB::select('select forget_names()');
        $this->assertSame(1, BoughtName::query()->count());
        DB::statement("update bought_names set created_at = now() - interval '31 days'");
        DB::select('select forget_names()');
        $this->assertSame(0, BoughtName::query()->count());
    }
}
