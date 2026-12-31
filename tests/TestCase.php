<?php

namespace Tests;

use App\Modules\Accounts\Models\User;
use App\Modules\Accounts\Models\UserKey;
use App\Modules\Messages\Contracts\SmsSender;
use App\Modules\Shops\Actions\CreateShop;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use App\Support\Totp;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

/** Tests run on real PostgreSQL, signed in with the same limited role as the website. */
abstract class TestCase extends BaseTestCase
{
    use DatabaseTransactions;

    protected FakeSms $sms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        // A call that no test expected must never leave this computer.
        Http::preventStrayRequests();
        $this->sms = new FakeSms;
        $this->app->instance(SmsSender::class, $this->sms);
    }

    protected function person(string $phone = '+8801712000001', ?string $name = 'Sabrina'): User
    {
        return User::query()->create(['phone' => $phone, 'name' => $name, 'locale' => 'bn'])->refresh();
    }

    /** Turns the second step on for this person and gives back the text the app would hold. */
    protected function withKey(User $user): string
    {
        app(Tenant::class)->actAs($user->id);
        $secret = Totp::newSecret();
        UserKey::query()->create(['user_id' => $user->id, 'secret' => $secret])->update(['confirmed_at' => now()]);

        return $secret;
    }

    protected function shop(User $owner, string $slug = 'rongdhonu'): Shop
    {
        return app(CreateShop::class)($owner, ucfirst($slug), $slug);
    }

    protected function seat(Shop $shop, User $user, Role $role): Member
    {
        return app(Tenant::class)->run($shop, fn () => Member::query()->create([
            'user_id' => $user->id, 'phone' => $user->phone, 'name' => $user->name,
            'role' => $role, 'status' => 'active', 'joined_at' => now(),
        ])->refresh());
    }
}
