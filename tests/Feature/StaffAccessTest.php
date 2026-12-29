<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

final class StaffAccessTest extends TestCase
{
    private User $owner;

    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = $this->person();
        $this->shop = $this->shop($this->owner);
    }

    private function signIn(string $phone): void
    {
        $this->post('/sign-out');
        $this->post('/sign-in', ['phone' => $phone]);
        $this->post('/sign-in/code', ['code' => $this->sms->lastCode()]);
    }

    private function member(string $phone): Member
    {
        return app(Tenant::class)->run($this->shop, fn () => Member::query()->with('adjustments')->where('phone', $phone)->sole());
    }

    public function test_an_invited_person_joins_by_signing_in_with_that_phone(): void
    {
        $this->actingAs($this->owner)->post('/s/rongdhonu/staff', ['name' => 'Imran', 'phone' => '01812-000001', 'role' => 'packer'])->assertSessionHasNoErrors();
        $this->assertSame('invited', $this->member('+8801812000001')->status);

        $this->signIn('01812000001');
        $seat = $this->member('+8801812000001')->id;
        $this->get('/s/rongdhonu')->assertNotFound();
        $this->get('/shops')->assertInertia(fn (Page $page) => $page->component('shops/choose')->where('invites.0.shop', 'Rongdhonu'));
        $this->post("/invites/$seat", ['yes' => true])->assertRedirect('/s/rongdhonu');
        $this->post("/invites/$seat", ['yes' => true])->assertRedirect('/s/rongdhonu');
        $this->get('/s/rongdhonu')->assertOk();
        $this->assertSame('active', $this->member('+8801812000001')->status);
        $this->assertSame(1, $this->logged('staff.joined'));
    }

    public function test_a_person_can_say_no_to_an_invitation(): void
    {
        $this->actingAs($this->owner)->post('/s/rongdhonu/staff', ['name' => 'Imran', 'phone' => '01812000001', 'role' => 'packer']);
        $seat = $this->member('+8801812000001')->id;

        $this->signIn('01812000001');
        $this->post("/invites/$seat", ['yes' => false])->assertRedirect('/shops');
        $this->get('/shops')->assertRedirect('/start');
        $this->get('/s/rongdhonu')->assertNotFound();
        $this->post("/invites/$seat", ['yes' => true])->assertNotFound();
        $this->assertSame(1, $this->logged('staff.declined'));
    }

    public function test_a_no_lasts(): void
    {
        $friend = $this->person('+8801812000001');
        $ask = fn () => $this->actingAs($this->owner)->post('/s/rongdhonu/staff', ['name' => 'Imran', 'phone' => '01812000001', 'role' => 'packer']);
        $no = fn () => $this->actingAs($friend)->post('/invites/'.$this->member('+8801812000001')->id, ['yes' => false])->assertRedirect('/shops');

        $ask()->assertSessionHasNoErrors();
        $no();
        $no();
        $ask()->assertSessionHasErrors('phone');
        $this->travel(29)->days();
        $ask()->assertSessionHasErrors('phone');
        $this->travel(2)->days();
        $ask()->assertSessionHasNoErrors();
        $no();
        $this->travel(400)->days();
        $ask()->assertSessionHasErrors('phone');
        $this->assertSame(2, $this->logged('staff.declined'));
    }

    public function test_new_invitations_cannot_hide_an_old_one(): void
    {
        $friend = $this->person('+8801812000001');
        $invite = fn (Shop $shop) => app(Tenant::class)->run($shop, fn () => Member::query()->create(['phone' => $friend->phone, 'role' => Role::Packer, 'status' => 'invited']));
        $invite($this->shop);
        config(['poshora.shops_per_person' => 30]);
        for ($i = 0; $i < 22; $i++) {
            $this->travel(1)->seconds();
            $invite($this->shop($this->owner, "pile-$i"));
        }

        $this->actingAs($friend)->get('/shops')->assertInertia(fn (Page $page) => $page->where('invites.0.shop', 'Rongdhonu'));
    }

    public function test_an_invitation_taken_back_cannot_be_joined(): void
    {
        $friend = $this->person('+8801812000001');
        $this->actingAs($this->owner)->post('/s/rongdhonu/staff', ['name' => 'Imran', 'phone' => '01812000001', 'role' => 'packer']);
        $seat = $this->member('+8801812000001')->id;
        $this->actingAs($friend)->get('/shops')->assertOk();
        $this->actingAs($this->owner)->delete("/s/rongdhonu/staff/$seat");
        $this->actingAs($friend)->post("/invites/$seat", ['yes' => true])->assertNotFound();
        $this->actingAs($friend)->get('/s/rongdhonu')->assertNotFound();
    }

    private function logged(string $action): int
    {
        return app(Tenant::class)->run($this->shop, fn () => DB::table('audit_entries')->where('action', $action)->count());
    }

    public function test_another_phone_does_not_get_the_invitation(): void
    {
        $this->actingAs($this->owner)->post('/s/rongdhonu/staff', ['name' => 'Imran', 'phone' => '01812000001', 'role' => 'manager']);

        $seat = $this->member('+8801812000001')->id;
        $this->signIn('01812000002');
        $this->get('/shops')->assertRedirect('/start');
        $this->post("/invites/$seat", ['yes' => true])->assertNotFound();
        $this->get('/s/rongdhonu')->assertNotFound();
        $this->assertSame('invited', $this->member('+8801812000001')->status);
    }

    public function test_only_the_owner_opens_the_staff_page(): void
    {
        foreach (Role::forStaff() as $i => $role) {
            $user = $this->person("+880181200000$i");
            $this->seat($this->shop, $user, $role);

            $this->actingAs($user)->get('/s/rongdhonu/staff')->assertForbidden();
            $this->actingAs($user)->post('/s/rongdhonu/staff', ['name' => 'Friend', 'phone' => '01912000000', 'role' => 'manager'])->assertForbidden();
        }
        $this->actingAs($this->owner)->get('/s/rongdhonu/staff')->assertInertia(fn (Page $page) => $page->component('shops/staff')->has('people', 5));
    }

    public function test_a_packer_is_refused_a_profit_page_until_it_is_given(): void
    {
        Route::middleware(['web', 'auth', 'in.shop', 'allow:costs'])->get('/s/{shop}/test-profit', fn () => 'profit');
        $packer = $this->person('+8801812000001');
        $seat = $this->seat($this->shop, $packer, Role::Packer);

        $this->actingAs($packer)->get('/s/rongdhonu/test-profit')->assertForbidden();
        $this->actingAs($this->owner)->patch("/s/rongdhonu/staff/$seat->id", ['role' => 'packer', 'on' => ['packing', 'costs']])->assertSessionHasNoErrors();
        $this->actingAs($packer)->get('/s/rongdhonu/test-profit')->assertOk();
    }

    public function test_only_the_difference_from_the_role_is_stored_and_logged(): void
    {
        $seat = $this->seat($this->shop, $this->person('+8801812000001', 'Mousumi'), Role::OrderStaff);

        $this->actingAs($this->owner)->patch("/s/rongdhonu/staff/$seat->id", ['role' => 'order_staff', 'on' => ['orders', 'customers', 'packing', 'costs']]);

        $saved = $this->member('+8801812000001')->adjustments->mapWithKeys(fn ($c) => [$c->permission->value => $c->allowed])->all();
        $this->assertEqualsCanonicalizing(['inbox', 'costs'], array_keys($saved));
        $this->assertFalse($saved['inbox']);
        $this->assertTrue($saved['costs']);

        $line = app(Tenant::class)->run($this->shop, fn () => DB::table('audit_entries')->where('action', 'staff.access_changed')->sole());
        $this->assertSame($this->owner->id, $line->user_id);
        $this->assertNotContains('costs', json_decode($line->before, true)['on']);
        $this->assertContains('costs', json_decode($line->after, true)['on']);
    }

    public function test_owner_only_rights_and_the_owner_role_cannot_be_given(): void
    {
        $seat = $this->seat($this->shop, $this->person('+8801812000001'), Role::Manager);
        $this->actingAs($this->owner);

        $this->patch("/s/rongdhonu/staff/$seat->id", ['role' => 'manager', 'on' => ['billing']])->assertSessionHasErrors('on.0');
        $this->patch("/s/rongdhonu/staff/$seat->id", ['role' => 'owner', 'on' => []])->assertSessionHasErrors('role');
        $this->post('/s/rongdhonu/staff', ['name' => 'Rival', 'phone' => '01912000000', 'role' => 'owner'])->assertSessionHasErrors('role');

        // Even a row written straight into the table gives nothing.
        app(Tenant::class)->run($this->shop, fn () => $seat->adjustments()->create(['permission' => 'billing', 'allowed' => true]));
        $this->assertFalse($this->member('+8801812000001')->may(Permission::Billing));
    }

    public function test_the_owner_cannot_be_changed_or_removed(): void
    {
        $id = $this->member($this->owner->phone)->id;
        $this->actingAs($this->owner);

        $this->patch("/s/rongdhonu/staff/$id", ['role' => 'packer', 'on' => []])->assertForbidden();
        $this->delete("/s/rongdhonu/staff/$id")->assertForbidden();
        $this->assertSame(Role::Owner, $this->member($this->owner->phone)->role);
    }

    public function test_a_removed_person_is_out_at_once_and_comes_back_clean(): void
    {
        $user = $this->person('+8801812000001', 'Imran');
        $seat = $this->seat($this->shop, $user, Role::Packer);
        $this->actingAs($this->owner)->patch("/s/rongdhonu/staff/$seat->id", ['role' => 'packer', 'on' => ['packing', 'costs']]);
        $this->actingAs($user)->get('/s/rongdhonu')->assertOk();

        $this->actingAs($this->owner)->delete("/s/rongdhonu/staff/$seat->id")->assertSessionHasNoErrors();
        $this->actingAs($user)->get('/s/rongdhonu')->assertNotFound();
        $this->actingAs($user)->get('/shops')->assertRedirect('/start');

        $this->actingAs($this->owner)->post('/s/rongdhonu/staff', ['name' => 'Imran', 'phone' => '01812000001', 'role' => 'packer'])->assertSessionHasNoErrors();
        $this->actingAs($user)->post("/invites/$seat->id", ['yes' => true])->assertRedirect('/s/rongdhonu');
        $this->assertFalse($this->member('+8801812000001')->may(Permission::Costs));
    }

    public function test_history_keeps_the_names_of_that_day(): void
    {
        $this->actingAs($this->owner);
        $this->post('/s/rongdhonu/staff', ['name' => 'Imran', 'phone' => '01812000001', 'role' => 'packer']);
        $this->delete('/s/rongdhonu/staff/'.$this->member('+8801812000001')->id);
        $this->post('/s/rongdhonu/staff', ['name' => 'Nasrin', 'phone' => '01812000001', 'role' => 'packer']);

        $this->get('/s/rongdhonu/staff')->assertInertia(fn (Page $page) => $page
            ->where('history.0.who', 'Nasrin')->where('history.0.by', 'Sabrina')
            ->where('history.1.who', 'Imran')->where('history.2.who', 'Imran'));
    }

    public function test_strange_input_is_cleaned_and_never_breaks_the_page(): void
    {
        $this->actingAs($this->owner);
        $this->post('/s/rongdhonu/staff', ['name' => "Im\0ran\u{202E}\u{9B}\r\nKhan\u{2028}\u{200F}\xC3", 'phone' => '01812000001', 'role' => 'packer'])->assertSessionHasNoErrors();
        $this->assertSame('Imran Khan ?', $this->member('+8801812000001')->name);

        $this->delete('/s/rongdhonu/staff/99999999999999999999')->assertNotFound();
        $this->delete('/s/rongdhonu/staff/999999999999999999')->assertNotFound();
    }

    public function test_the_same_phone_cannot_be_added_twice(): void
    {
        $this->actingAs($this->owner);
        $this->post('/s/rongdhonu/staff', ['name' => 'Imran', 'phone' => '01812000001', 'role' => 'packer'])->assertSessionHasNoErrors();
        $this->post('/s/rongdhonu/staff', ['name' => 'Imran', 'phone' => '+8801812000001', 'role' => 'manager'])->assertSessionHasErrors('phone');
        $this->post('/s/rongdhonu/staff', ['name' => 'Me', 'phone' => $this->owner->phone, 'role' => 'manager'])->assertSessionHasErrors('phone');
    }

    public function test_one_person_can_work_in_two_shops_with_different_rights(): void
    {
        $user = $this->person('+8801812000001');
        $this->seat($this->shop, $user, Role::Packer);
        $this->shop($user, 'own-shop');

        $this->actingAs($user)->get('/s/own-shop/staff')->assertOk();
        $this->actingAs($user)->get('/s/rongdhonu/staff')->assertForbidden();
    }
}
