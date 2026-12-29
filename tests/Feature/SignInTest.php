<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use Laravel\Socialite\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;
use Tests\TestCase;

final class SignInTest extends TestCase
{
    private function askForCode(string $phone = '01712-448093'): string
    {
        $this->post('/sign-in', ['phone' => $phone])->assertRedirect('/sign-in/code');

        return $this->sms->lastCode();
    }

    public function test_a_new_person_signs_in_with_a_phone_code(): void
    {
        $code = $this->askForCode();
        $this->assertSame('+8801712448093', $this->sms->sent[0]['phone']);

        $this->post('/sign-in/code', ['code' => $code])->assertRedirect('/shops');

        $this->assertAuthenticated();
        $this->assertSame(1, User::query()->where('phone', '+8801712448093')->count());
    }

    public function test_the_code_is_not_kept_in_readable_form(): void
    {
        $code = $this->askForCode();

        $this->assertStringNotContainsString($code, (string) DB::table('sign_in_codes')->value('code_hash'));
    }

    public function test_bangla_digits_work_in_the_code(): void
    {
        $code = $this->askForCode();
        $bangla = str_replace(['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'], ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯'], $code);

        $this->post('/sign-in/code', ['code' => $bangla])->assertRedirect('/shops');
    }

    public function test_a_code_works_only_once(): void
    {
        $code = $this->askForCode();
        $this->post('/sign-in/code', ['code' => $code]);
        $this->post('/sign-out');

        $this->withSession(['sign_in' => ['phone' => '+8801712448093', 'code' => (int) DB::table('sign_in_codes')->max('id')]])
            ->post('/sign-in/code', ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_five_wrong_tries_kill_the_code(): void
    {
        $code = $this->askForCode();
        $wrong = $code === '111111' ? '222222' : '111111';

        for ($i = 0; $i < 5; $i++) {
            $this->post('/sign-in/code', ['code' => $wrong])->assertSessionHasErrors('code');
        }

        $this->post('/sign-in/code', ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_an_old_code_does_not_work(): void
    {
        $code = $this->askForCode();
        $this->travel(6)->minutes();

        $this->post('/sign-in/code', ['code' => $code])->assertSessionHasErrors('code');
    }

    public function test_a_code_for_one_phone_does_not_open_another(): void
    {
        $code = $this->askForCode();

        $this->withSession(['sign_in' => ['phone' => '+8801812000000', 'code' => (int) DB::table('sign_in_codes')->max('id')]])
            ->post('/sign-in/code', ['code' => $code])->assertSessionHasErrors('code');
        $this->assertGuest();
    }

    public function test_a_second_sms_must_wait_a_minute_and_five_an_hour_is_the_most(): void
    {
        $this->askForCode();
        $this->post('/sign-in', ['phone' => '01712448093'])->assertSessionHasErrors('phone');
        $this->assertCount(1, $this->sms->sent);

        for ($i = 0; $i < 6; $i++) {
            $this->travel(61)->seconds();
            $this->post('/sign-in', ['phone' => '01712448093']);
        }
        $this->assertCount(5, $this->sms->sent);
    }

    /** A stranger asks for the same phone and guesses wrong on purpose. */
    public function test_a_stranger_cannot_use_up_the_owners_code(): void
    {
        $code = $this->askForCode();
        $mine = ['phone' => '+8801712448093', 'code' => (int) DB::table('sign_in_codes')->max('id')];

        $this->flushSession();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->post('/sign-in', ['phone' => '01712448093']);
        $wrong = $this->sms->lastCode() === '111111' ? '222222' : '111111';
        for ($i = 0; $i < 6; $i++) {
            $this->post('/sign-in/code', ['code' => $wrong]);
        }
        $this->post('/sign-in/code', ['code' => $code])->assertSessionHasErrors('code');

        $this->flushSession();
        $this->withSession(['sign_in' => $mine])->post('/sign-in/code', ['code' => $code])->assertRedirect('/shops');
    }

    public function test_strangers_cannot_lock_out_a_browser_that_signed_in_before(): void
    {
        $this->post('/sign-in', ['phone' => '01712448093']);
        $done = $this->post('/sign-in/code', ['code' => $this->sms->lastCode()]);
        $known = $done->getCookie('known_phone')?->getValue();
        $this->post('/sign-out');

        for ($i = 1; $i <= 12; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.$i"])->post('/sign-in', ['phone' => '01712448093']);
        }
        $this->assertCount(10, $this->sms->sent, 'one phone gets ten SMS an hour from strangers at most');

        $this->withCookie('known_phone', (string) $known)->post('/sign-in', ['phone' => '01712448093'])->assertSessionHasNoErrors();
        $this->assertCount(11, $this->sms->sent);
    }

    public function test_the_language_switch_never_leads_to_another_site(): void
    {
        $this->from('https://evil.example/page')->post('/language', ['locale' => 'en'])->assertRedirect('/');
        $this->from(url('/sign-in'))->post('/language', ['locale' => 'en'])->assertRedirect('/sign-in');
    }

    public function test_a_wrong_number_gets_no_sms(): void
    {
        $this->post('/sign-in', ['phone' => '0171244'])->assertSessionHasErrors('phone');
        $this->assertCount(0, $this->sms->sent);
    }

    public function test_google_is_closed_until_its_keys_are_set(): void
    {
        $this->get('/auth/google')->assertNotFound();
        $this->get('/auth/google/back')->assertNotFound();
    }

    private function openGoogle(): void
    {
        config(['services.google.client_id' => 'id', 'services.google.client_secret' => 'secret']);
        $google = (new GoogleUser)->map(['id' => 'g-1', 'name' => 'Sabrina Haque', 'email' => 'sabrina@example.com']);
        Socialite::shouldReceive('driver->user')->andReturn($google);

        $this->get('/auth/google/back')->assertRedirect('/sign-in');
        $this->assertGuest();
    }

    public function test_google_asks_for_the_phone_once_and_makes_one_account(): void
    {
        $this->openGoogle();
        $this->assertSame(0, User::query()->count());

        $this->post('/sign-in/code', ['code' => $this->askForCode()])->assertRedirect('/auth/google/join');
        $this->assertNull(User::query()->sole()->google_id);
        $this->get('/auth/google/join')->assertInertia(fn (Page $page) => $page->component('accounts/google')->where('email', 'sabrina@example.com'));
        $this->post('/auth/google/join', ['yes' => true])->assertRedirect('/shops');
        $this->assertSame('g-1', User::query()->sole()->google_id);
        $this->assertSame('Sabrina Haque', User::query()->sole()->name);

        $this->post('/sign-out');
        $this->get('/auth/google/back')->assertRedirect('/shops');
        $this->assertAuthenticated();
        $this->assertSame(1, User::query()->count());
    }

    /** Two people, one computer: the second must not get the first one's Google. */
    public function test_a_google_left_open_is_never_joined_without_a_yes(): void
    {
        $owner = $this->person('+8801712448093', 'Karim');
        $this->openGoogle();

        $this->post('/sign-in/code', ['code' => $this->askForCode()])->assertRedirect('/auth/google/join');
        $this->assertNull($owner->refresh()->google_id);

        $this->post('/auth/google/join', ['yes' => false])->assertRedirect('/shops');
        $this->assertNull($owner->refresh()->google_id);

        // The offer is gone, so a later yes changes nothing.
        $this->post('/auth/google/join', ['yes' => true]);
        $this->assertNull($owner->refresh()->google_id);
    }

    public function test_a_google_left_open_ends_after_ten_minutes_or_by_not_me(): void
    {
        $this->openGoogle();
        $this->get('/sign-in')->assertInertia(fn (Page $page) => $page->where('googleEmail', 'sabrina@example.com'));
        $this->post('/auth/google/forget')->assertRedirect('/sign-in');
        $this->get('/sign-in')->assertInertia(fn (Page $page) => $page->where('googleEmail', null));

        $this->withSession(['google' => ['id' => 'g-1', 'email' => 'sabrina@example.com', 'name' => null, 'at' => time() - 601]])
            ->post('/sign-in/code', ['code' => $this->askForCode()])->assertRedirect('/shops');
        $this->assertNull(User::query()->sole()->google_id);
    }

    public function test_the_language_is_remembered(): void
    {
        $user = $this->person();
        $this->actingAs($user)->post('/language', ['locale' => 'en'])->assertRedirect();
        $this->assertSame('en', $user->refresh()->locale);
        $this->actingAs($user)->post('/language', ['locale' => 'fr'])->assertSessionHasErrors('locale');
    }
}
