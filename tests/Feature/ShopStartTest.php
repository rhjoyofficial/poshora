<?php

namespace Tests\Feature;

use App\Modules\Shops\Actions\SuggestAddresses;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Inertia\Testing\AssertableInertia as Page;
use Tests\TestCase;

final class ShopStartTest extends TestCase
{
    public function test_a_guest_is_sent_to_sign_in(): void
    {
        $this->get('/shops')->assertRedirect('/sign-in');
        $this->get('/start')->assertRedirect('/sign-in');
    }

    public function test_a_new_person_opens_a_shop(): void
    {
        $user = $this->person();
        $this->actingAs($user)->get('/shops')->assertRedirect('/start');
        $this->post('/start', ['name' => 'Rongdhonu Sari Ghor'])->assertRedirect('/start/address');
        $this->get('/start/address')->assertInertia(fn (Page $page) => $page->component('shops/address')
            ->has('addresses', 3)->where('addresses.0', 'rongdhonu-sari-ghor'));
        $this->post('/start/address', ['slug' => 'rongdhonu-sari-ghor'])->assertRedirect('/s/rongdhonu-sari-ghor/begin');

        $this->get('/s/rongdhonu-sari-ghor')->assertInertia(fn (Page $page) => $page->component('shops/today')
            ->where('shop.name', 'Rongdhonu Sari Ghor')->where('seat.role', 'owner'));
        $this->get('/shops')->assertRedirect('/s/rongdhonu-sari-ghor');

        $owner = app(Tenant::class)->run(Shop::query()->sole(), fn () => Member::query()->sole());
        $this->assertSame($user->id, $owner->user_id);
    }

    public function test_a_bangla_name_still_gets_three_addresses(): void
    {
        $ideas = app(SuggestAddresses::class)('রঙধনু শাড়ি ঘর');

        $this->assertCount(3, $ideas);
        foreach ($ideas as $idea) {
            $this->assertTrue(SuggestAddresses::isAllowed($idea), $idea);
        }
    }

    public function test_taken_reserved_and_broken_addresses_are_refused(): void
    {
        $this->shop($this->person());
        $second = $this->person('+8801712000002');

        foreach (['rongdhonu', 'admin', 'bkash', 'a', '-abc', 'abc-', 'ABC', 'a b c', 'xn--abc', "ab\nc", str_repeat('a', 41)] as $slug) {
            $this->actingAs($second)->withSession(['start' => ['name' => 'Second']])
                ->post('/start/address', ['slug' => $slug])->assertSessionHasErrors('slug');
        }
        $this->assertSame(1, Shop::query()->count());
        $this->assertFalse(SuggestAddresses::isAllowed("abc\n"));

        // Nobody can look like us or like a company that holds money.
        foreach (['poshora-login', 'my-poshora', 'bkash-payment', 'nagad-pay', 'rocket-refund', 'bkashpay', 'mybkash', 'b-kash', 'my-b-kash', 'nagadhelp', 'poshorasupport', 'rocketpay', 'rocket24', 'upaylogin', 'verify', 'sign-in', 'mta-sts'] as $slug) {
            $this->assertFalse(SuggestAddresses::isAllowed($slug), $slug);
        }
        foreach (['rocketeer-toys', 'rupayan-fashion', 'club-kashmir', 'kashmiri-shawl'] as $slug) {
            $this->assertTrue(SuggestAddresses::isAllowed($slug), $slug);
        }
        $ideas = app(SuggestAddresses::class)('Poshora Support');
        $this->assertCount(3, $ideas);
        $this->assertStringNotContainsString('poshora', implode(' ', $ideas));
    }

    public function test_one_person_cannot_collect_addresses(): void
    {
        config(['poshora.shops_per_person' => 2]);
        $user = $this->person();
        $this->shop($user);
        $this->shop($user, 'second-shop');

        $this->actingAs($user)->withSession(['start' => ['name' => 'Third']])
            ->post('/start/address', ['slug' => 'third-shop'])->assertSessionHasErrors('slug');
        $this->assertSame(2, Shop::query()->count());
    }

    public function test_a_person_with_two_shops_chooses(): void
    {
        $user = $this->person();
        $this->shop($user);
        $this->shop($user, 'second-shop');
        $this->shop($this->person('+8801712000002'), 'not-mine');

        $this->actingAs($user)->get('/shops')->assertInertia(fn (Page $page) => $page->component('shops/choose')->has('shops', 2));
    }
}
