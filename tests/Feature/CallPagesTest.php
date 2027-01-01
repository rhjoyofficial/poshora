<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Calls\Actions\HearCall;
use App\Modules\Calls\Models\Call;
use App\Modules\Calls\Models\CallLine;
use App\Modules\Calls\Told;
use App\Modules\Orders\Models\Customer;
use App\Modules\Shops\Enums\Role;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Page;
use Symfony\Component\HttpFoundation\Response;
use Tests\PlanCase;

/** What people of the shop see of calls, and what each of them may do. */
final class CallPagesTest extends PlanCase
{
    /** @var list<string> */
    protected array $connectionsToTransact = ['owner'];

    private const BUYER = '+8801819336200';

    private const HOME = '/s/rongdhonu';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow();
        Cache::flush();
        $this->assertSame(0, Artisan::call('calls:line', ['shop' => $this->shop->slug, 'number' => '09617 000001']));
    }

    protected function rights(): void
    {
        config(['database.default' => 'owner']);
    }

    public function test_an_order_and_its_customer_show_the_calls(): void
    {
        $order = $this->in(fn () => $this->written());
        $this->missed();
        $this->missed();
        $customer = $this->in(fn () => Customer::query()->sole()->id);
        foreach (["/orders/$order->id", "/customers/$customer"] as $page) {
            $this->actingAs($this->owner)->get(self::HOME.$page)->assertInertia(fn (Page $on) => $on->where('calls.line', '09617000001')->where('calls.missed', 2)->has('calls.rows', 2)
                ->where('calls.rows.0.waits', true)->where('calls.price', '1')->where('calls.minutes', 10)->where('seat.calls', 1));
        }

        // Who packs does not call buyers, and learns nothing of calls.
        $packer = $this->person('+8801711111112');
        $this->in(fn () => DB::table('orders')->where('id', $order->id)->update(['state' => 'confirmed']));
        $this->seat($this->shop, $packer, Role::Packer);
        $this->actingAs($packer)->get(self::HOME."/orders/$order->id")->assertOk()->assertInertia(fn (Page $on) => $on->where('calls', null)->where('seat.calls', null));
        $this->get(self::HOME.'/calls')->assertForbidden();
        $this->post(self::HOME.'/calls', ['phone' => self::BUYER])->assertForbidden();
    }

    public function test_a_call_is_made_from_the_order_and_from_a_typed_number(): void
    {
        $order = $this->in(fn () => $this->written())->id;
        $staff = $this->person('+8801711111112');
        $this->seat($this->shop, $staff, Role::OrderStaff);
        $this->call_($staff, ['phone' => '০১৮১৯-৩৩৬২০০', 'order' => $order])->assertRedirect()->assertSessionHasNoErrors();
        $call = $this->in(fn () => Call::query()->sole());
        $this->assertSame(['out', self::BUYER, $order, $staff->id, 'ringing'], [$call->way, $call->phone, $call->order_id, $call->user_id, $call->state]);

        // That call holds all the money there is.
        $this->call_($this->owner, ['phone' => '01711119999'])->assertRedirect()->assertSessionHasErrors(['phone' => __('calls.refused.held')]);
        $this->in(fn () => $call->become('missed'));

        // An order that is not of this number is not written down with it.
        $this->call_($this->owner, ['phone' => '01711119999', 'order' => $order])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($this->in(fn () => Call::query()->latest('id')->firstOrFail()->order_id));

        foreach (['999', '16263', '+442079460958', '09617000001', '', 'x'] as $wrong) {
            $this->call_($this->owner, ['phone' => $wrong])->assertRedirect()->assertSessionHasErrors('phone');
        }
        $this->call_($this->owner, ['phone' => self::BUYER])->assertRedirect()->assertSessionHasErrors(['phone' => __('calls.refused.busy')]);
        $this->assertSame(2, $this->in(fn () => Call::query()->count()));
    }

    public function test_the_list_shows_each_person_once_and_finds_by_name_and_number(): void
    {
        $this->in(fn () => $this->written());
        foreach ([self::BUYER, self::BUYER, '+8801711119999', null, null] as $phone) {
            $this->missed($phone);
        }
        $this->actingAs($this->owner)->get(self::HOME.'/calls')->assertInertia(fn (Page $on) => $on->component('calls/index')->where('tab', 'missed')->where('waiting', 3)->has('rows', 3)
            ->where('rows.0.phone', null)->where('rows.0.times', 2)->where('rows.2.name', 'Labonee')->where('rows.2.times', 2)->has('rows.2.order'));
        $this->get(self::HOME.'/calls?tab=all')->assertInertia(fn (Page $on) => $on->where('tab', 'all')->has('rows', 5));
        foreach (['labo' => 2, '01819' => 2, '1111999' => 1, 'nobody%' => 0] as $words => $found) {
            $this->get(self::HOME.'/calls?tab=missed&q='.urlencode((string) $words))->assertInertia(fn (Page $on) => $on->where('tab', 'all')->has('rows', $found));
        }

        // Done is said of a person. A call that comes after the page was opened still waits.
        $seen = $this->in(fn () => Call::query()->where('phone', self::BUYER)->max('id'));
        $this->missed();
        $this->post(self::HOME."/calls/$seen", ['done' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([1, 3], $this->in(fn () => [Call::missed()->where('phone', self::BUYER)->count(), Call::waiting()]));
        $hidden = $this->in(fn () => Call::query()->whereNull('phone')->max('id'));
        $this->post(self::HOME."/calls/$hidden", ['done' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, $this->in(fn () => Call::waiting()));
    }

    public function test_a_note_does_not_wipe_out_that_of_another_person(): void
    {
        $this->missed();
        $row = null;
        $this->actingAs($this->owner)->get(self::HOME.'/calls')->assertInertia(function (Page $on) use (&$row): void {
            $row = $on->toArray()['props']['rows'][0];
        });
        $this->assertIsArray($row);
        $this->post(self::HOME."/calls/{$row['id']}", ['note' => 'Wants the blue one', 'seen' => $row['seen']])->assertRedirect()->assertSessionHasNoErrors();
        $this->post(self::HOME."/calls/{$row['id']}", ['note' => 'x', 'seen' => $row['seen']])->assertRedirect()->assertSessionHasErrors('seen');
        $this->post(self::HOME."/calls/{$row['id']}", ['note' => 'x'])->assertRedirect()->assertSessionHasErrors('seen');
        $this->assertSame('Wants the blue one', $this->in(fn () => Call::query()->sole()->note));

        $this->shop($them = $this->person('+8801711111119'), 'nokshi');
        $this->actingAs($them)->post("/s/nokshi/calls/{$row['id']}", ['done' => true])->assertNotFound();
    }

    public function test_only_people_who_work_on_orders_are_rung(): void
    {
        $seats = [];
        foreach ([Role::OrderStaff, Role::Packer, Role::Manager, Role::OrderStaff] as $n => $role) {
            $seats[] = $this->seat($this->shop, $this->person("+880171111112$n"), $role)->id;
        }
        $mine = $this->in(fn () => CallLine::query()->sole()->ring[0]);
        $this->actingAs($this->owner)->get(self::HOME.'/calls')->assertInertia(fn (Page $on) => $on->has('people', 4)->where('people.0.rings', true));
        $ring = fn (array $who) => $this->post(self::HOME.'/calls/ring', ['ring' => $who])->assertRedirect();
        $ring([$seats[2], $seats[0]])->assertSessionHasNoErrors();
        $this->assertSame([$seats[2], $seats[0]], $this->in(fn () => CallLine::query()->sole()->ring));
        $ring([$seats[1]])->assertSessionHasErrors('ring.0');
        $ring([$mine, $seats[0], $seats[2], $seats[3]])->assertSessionHasErrors('ring');
        $ring([999999])->assertSessionHasErrors('ring.0');
        $ring([])->assertSessionHasNoErrors();
        $this->assertSame(2, $this->in(fn () => DB::table('audit_entries')->where('action', 'calls.ring')->count()));

        $staff = User::query()->where('phone', '+8801711111120')->sole();
        $this->actingAs($staff)->get(self::HOME.'/calls')->assertInertia(fn (Page $on) => $on->where('people', null)->where('practice', false));
        $this->post(self::HOME.'/calls/ring', ['ring' => []])->assertForbidden();
        $this->post(self::HOME.'/calls/practice', ['what' => 'in'])->assertForbidden();
    }

    public function test_a_shop_without_a_number_and_a_site_without_a_company(): void
    {
        $owner = $this->person('+8801711111119');
        $this->shop($owner, 'nokshi');
        $this->actingAs($owner)->get('/s/nokshi/calls')->assertInertia(fn (Page $on) => $on->where('start', null)->where('seat.calls', null)->where('practice', true));
        $this->post('/s/nokshi/calls', ['phone' => self::BUYER])->assertRedirect()->assertSessionHasErrors(['phone' => __('calls.refused.line')]);
        $this->post('/s/nokshi/calls/practice', ['what' => 'line'])->assertRedirect()->assertSessionHasNoErrors();
        $this->post('/s/nokshi/calls/practice', ['what' => 'in', 'phone' => '01819336200'])->assertRedirect()->assertSessionHasNoErrors();
        $this->get('/s/nokshi/calls')->assertInertia(fn (Page $on) => $on->where('rows.0.open', true)->where('seat.calls', 0));

        config(['poshora.calls.driver' => 'off']);
        $this->get('/s/nokshi/calls')->assertNotFound();
        $this->get('/s/nokshi')->assertInertia(fn (Page $on) => $on->where('seat.calls', null));
        $this->post('/s/nokshi/calls/practice', ['what' => 'in'])->assertNotFound();
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function in(Closure $work): mixed
    {
        $this->enter();

        return $work();
    }

    /**
     * @param  array<string, mixed>  $what
     * @return TestResponse<Response>
     */
    private function call_(User $who, array $what): TestResponse
    {
        return $this->actingAs($who)->from(self::HOME.'/calls')->post(self::HOME.'/calls', $what);
    }

    private function missed(?string $phone = self::BUYER): void
    {
        $this->in(fn () => app(HearCall::class)->tell(new Told((string) Str::uuid(), 'in', 'missed', null, $phone)));
    }
}
