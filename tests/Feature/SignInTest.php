<?php

namespace Tests\Feature;

use App\Modules\Accounts\Actions\SendSignInCode;
use App\Modules\Accounts\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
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

    public function test_a_second_sms_must_wait_a_minute(): void
    {
        $this->askForCode();
        $this->post('/sign-in', ['phone' => '01712448093'])->assertSessionHasErrors('phone');
        $this->assertCount(1, $this->sms->sent);

        // A wrong number that is corrected does not have to wait.
        $this->post('/sign-in', ['phone' => '01712448094'])->assertSessionHasNoErrors();

        $this->travel(61)->seconds();
        $this->post('/sign-in', ['phone' => '01712448093'])->assertSessionHasNoErrors();
        $this->assertCount(3, $this->sms->sent);
    }

    /** Other people, other browsers, each on its own address. */
    private function strangersAsk(int $times, string $phone = '01712448093'): void
    {
        for ($i = 1; $i <= $times; $i++) {
            $this->flushSession();
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.$i])->post('/sign-in', ['phone' => $phone]);
        }
        $this->flushSession();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7']);
    }

    public function test_strangers_cannot_keep_a_new_owner_out(): void
    {
        $this->strangersAsk(25);
        $this->assertCount(6, $this->sms->sent, 'five short codes and one long one');
        $newest = $this->sms->lastCode();
        $this->assertSame(10, strlen($newest));

        // The owner gets no new SMS, but holds the phone with the newest one.
        $this->post('/sign-in', ['phone' => '01712448093'])->assertRedirect('/sign-in/code');
        $this->assertCount(6, $this->sms->sent);
        $this->get('/sign-in/code')->assertInertia(fn (Page $page) => $page->where('long', true));
        $this->post('/sign-in/code', ['code' => $newest])->assertRedirect('/shops');
        $this->assertAuthenticated();
    }

    public function test_wrong_guesses_cannot_use_up_a_long_code(): void
    {
        $this->strangersAsk(6);
        $newest = $this->sms->lastCode();
        $this->post('/sign-in', ['phone' => '01712448093']);
        for ($i = 0; $i < 12; $i++) {
            $this->post('/sign-in/code', ['code' => '1000000000'])->assertSessionHasErrors('code');
        }
        $this->post('/sign-in/code', ['code' => $newest])->assertRedirect('/shops');

        // Once only, also for the others who asked.
        $this->post('/sign-out');
        $row = (int) DB::table('sign_in_codes')->where('kind', 'long')->value('id');
        $this->withSession(['sign_in' => ['phone' => '+8801712448093', 'code' => $row]])
            ->post('/sign-in/code', ['code' => $newest])->assertSessionHasErrors('code');
    }

    public function test_the_newest_message_works_also_if_it_came_after_the_owner_asked(): void
    {
        $this->strangersAsk(6);
        $older = $this->sms->lastCode();
        $this->travel(9)->minutes();
        $this->post('/sign-in', ['phone' => '01712448093'])->assertRedirect('/sign-in/code');
        $asked = session('sign_in');

        $this->travel(2)->minutes();
        $this->strangersAsk(1);
        $this->assertCount(7, $this->sms->sent);
        $this->assertNotSame($older, $this->sms->lastCode());

        // Also a little later, when the code this browser asked for has ended.
        $this->travel(5)->minutes();
        $this->flushSession();
        $this->withSession(['sign_in' => $asked])->post('/sign-in/code', ['code' => $older])->assertSessionHasErrors('code');
        $this->withSession(['sign_in' => $asked])->post('/sign-in/code', ['code' => $this->sms->lastCode()])->assertRedirect('/shops');
    }

    public function test_a_message_that_did_not_go_out_leaves_no_code_behind(): void
    {
        $this->strangersAsk(5);
        $this->sms->broken = true;
        $this->post('/sign-in', ['phone' => '01712448093'])->assertSessionHasErrors('phone');
        $this->assertSame(0, DB::table('sign_in_codes')->where('kind', 'long')->whereNull('used_at')->count());

        $this->sms->broken = false;
        $this->travel(61)->seconds();
        $this->post('/sign-in', ['phone' => '01712448093'])->assertRedirect('/sign-in/code');
        $this->assertCount(6, $this->sms->sent);
        $this->post('/sign-in/code', ['code' => $this->sms->lastCode()])->assertRedirect('/shops');
    }

    public function test_a_sender_that_answers_with_an_error_does_not_open_the_limit(): void
    {
        // The message may have gone out all the same, and each one costs money.
        $this->sms->broken = true;
        for ($i = 0; $i < 40; $i++) {
            try {
                app(SendSignInCode::class)('+8801712448093', '203.0.113.9', "browser $i", true);
            } catch (ValidationException) {
            }
        }
        $this->assertSame(5 + 8, $this->sms->tried);
    }

    public function test_a_sender_that_was_down_for_a_while_does_not_shut_the_owner_out(): void
    {
        $this->sms->broken = true;
        foreach (range(1, 40) as $n) {
            $this->flushSession();
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.$n])->post('/sign-in', ['phone' => '01712000001']);
        }
        $this->assertSame(13, DB::table('sign_in_codes')->count());

        $this->sms->broken = false;
        $this->flushSession();
        $this->post('/sign-in', ['phone' => '01712000001'])->assertSessionHasErrors(['phone' => __('auth.sms_down', ['minutes' => 5], 'bn')]);
        $this->travel(301)->seconds();
        $this->flushSession();
        $this->post('/sign-in', ['phone' => '01712000001'])->assertSessionHasNoErrors()->assertRedirect('/sign-in/code');
        $this->assertCount(1, $this->sms->sent);
    }

    public function test_a_long_code_that_was_never_sent_is_replaced_after_a_minute(): void
    {
        $this->strangersAsk(6);
        $this->assertCount(6, $this->sms->sent);
        // As if the server had stopped between saving and sending.
        DB::table('sign_in_codes')->where('kind', 'long')->update(['sent_at' => null]);

        $this->post('/sign-in', ['phone' => '01712448093'])->assertRedirect('/sign-in/code');
        $this->assertCount(6, $this->sms->sent, 'it may still be on its way');
        $this->travel(61)->seconds();
        $this->post('/sign-in', ['phone' => '01712448093'])->assertRedirect('/sign-in/code');
        $this->assertCount(7, $this->sms->sent);
    }

    public function test_one_phone_gets_few_sms_and_few_guesses_an_hour(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $this->strangersAsk(8);
            $this->travel(5)->minutes();
        }
        $this->assertLessThanOrEqual(11 + 1, count($this->sms->sent));
        // Only short codes can be guessed: five of them, five tries each.
        $this->assertLessThanOrEqual(5, DB::table('sign_in_codes')->where('kind', 'browser')->where('created_at', '>', now()->subHour())->count());
    }

    public function test_a_long_code_already_sent_works_when_no_more_sms_may_go_out(): void
    {
        config(['poshora.sms_limits' => ['address' => 30, 'all' => 6]]);
        $this->strangersAsk(20);
        $this->assertCount(6, $this->sms->sent);

        $this->post('/sign-in', ['phone' => '01712448094'])->assertSessionHasErrors('phone');
        $this->post('/sign-in', ['phone' => '01712448093'])->assertRedirect('/sign-in/code');
        $this->post('/sign-in/code', ['code' => $this->sms->lastCode()])->assertRedirect('/shops');
        $this->assertCount(6, $this->sms->sent);
    }

    public function test_one_address_and_all_together_have_a_limit(): void
    {
        config(['poshora.sms_limits' => ['address' => 3, 'all' => 5]]);
        $ask = function (string $ip, int $n) {
            $this->flushSession();

            return $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/sign-in', ['phone' => '0171200000'.$n]);
        };

        foreach ([1, 2, 3] as $n) {
            $ask("2001:db8:1:2::$n", $n)->assertSessionHasNoErrors();
        }
        $ask('2001:db8:1:2:ffff::1', 4)->assertSessionHasErrors('phone');
        $this->assertCount(3, $this->sms->sent, 'one IPv6 block counts as one address');

        $ask('203.0.113.1', 5)->assertSessionHasNoErrors();
        $ask('203.0.113.2', 6)->assertSessionHasNoErrors();
        $ask('203.0.113.3', 7)->assertSessionHasErrors('phone');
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

    public function test_a_browser_that_signed_in_before_gets_a_short_code_for_each_of_its_phones(): void
    {
        $cookie = '';
        foreach (['01712448093', '01712448094'] as $phone) {
            $this->withCookie('known_phone', $cookie)->post('/sign-in', ['phone' => $phone]);
            $cookie = (string) $this->post('/sign-in/code', ['code' => $this->sms->lastCode()])->getCookie('known_phone')?->getValue();
            $this->post('/sign-out');
        }

        foreach (['01712448093', '01712448094'] as $phone) {
            $this->withCookie('known_phone', '')->strangersAsk(9, $phone);
            $before = count($this->sms->sent);
            $this->withCookie('known_phone', $cookie)->post('/sign-in', ['phone' => $phone])->assertSessionHasNoErrors();
            $this->assertCount($before + 1, $this->sms->sent);
            $this->assertSame(6, strlen($this->sms->lastCode()));
        }
    }

    public function test_nothing_sends_a_person_back_to_another_site(): void
    {
        $evil = 'https://evil.example/page';
        $this->withHeader('referer', $evil)->post('/language', ['locale' => 'en'])->assertRedirect('/');
        $this->withHeader('referer', $evil)->post('/language', ['locale' => 'xx'])->assertRedirect('/');
        $this->withHeader('referer', $evil)->post('/sign-in', ['phone' => 'x'])->assertRedirect('/');
        $this->withHeader('referer', 'https://localhost.evil.example/')->post('/language', ['locale' => 'en'])->assertRedirect('/');
        $this->withHeader('referer', url('/sign-in'))->post('/language', ['locale' => 'en'])->assertRedirect('/sign-in');

        // An expired page goes back too.
        Route::middleware('web')->post('/test-expired', fn () => throw new TokenMismatchException);
        $this->withHeader('referer', $evil)->post('/test-expired')->assertRedirect('/');
    }

    public function test_only_our_own_proxy_is_believed_and_never_about_the_site_name(): void
    {
        Route::middleware('web')->get('/test-who', fn (Request $request) => [$request->ip(), $request->getHost(), $request->isSecure()]);
        $sent = ['X-Forwarded-For' => '203.0.113.50', 'X-Forwarded-Host' => 'evil.example', 'X-Forwarded-Proto' => 'https'];

        TrustProxies::flushState();
        config(['poshora.trusted_proxies' => null]);
        (new AppServiceProvider($this->app))->boot();
        $this->get('/test-who', $sent)->assertExactJson(['127.0.0.1', 'localhost', false]);

        config(['poshora.trusted_proxies' => '10.0.0.1, 127.0.0.1']);
        (new AppServiceProvider($this->app))->boot();
        $this->get('/test-who', $sent)->assertExactJson(['203.0.113.50', 'localhost', true]);
        TrustProxies::flushState();
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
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
