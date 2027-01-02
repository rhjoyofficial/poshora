<?php

namespace Tests\Feature;

use App\Modules\Accounts\Jobs\WarnOfLoss;
use App\Modules\Accounts\Models\RecoveryCode;
use App\Modules\Accounts\Models\User;
use App\Modules\Accounts\Models\UserKey;
use App\Modules\Accounts\SecondStep;
use App\Support\Tenancy\Tenant;
use App\Support\Totp;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Page;
use RuntimeException;
use Tests\TestCase;

/** The second proof: a code from an app, after the phone. */
final class SecondStepTest extends TestCase
{
    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->startOfMinute());
        $this->owner = $this->person();
    }

    private function me(): void
    {
        app(Tenant::class)->actAs($this->owner->id);
    }

    private function now(string $secret, int $steps = 0): string
    {
        return Totp::at($secret, intdiv(now()->getTimestamp(), Totp::SECONDS) + $steps);
    }

    /** As far as the phone goes. */
    private function phone(): void
    {
        $this->post('/sign-in', ['phone' => $this->owner->phone])->assertRedirect('/sign-in/code');
        $this->post('/sign-in/code', ['code' => $this->sms->lastCode()])->assertRedirect('/sign-in/second');
    }

    private function out(): void
    {
        Auth::guard('web')->logoutCurrentDevice();
        $this->flushSession();
    }

    public function test_the_codes_are_those_of_the_standard(): void
    {
        // RFC 6238, appendix B, the last six digits.
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        foreach ([59 => '287082', 1111111109 => '081804', 1111111111 => '050471', 1234567890 => '005924', 2000000000 => '279037', 20000000000 => '353130'] as $at => $code) {
            $this->assertSame($code, Totp::at($secret, intdiv($at, 30)));
            $this->assertSame(intdiv($at, 30), Totp::step($secret, $code, $at, 0));
            // A clock may be half a minute off, not a whole one.
            $this->assertSame(intdiv($at, 30), Totp::step($secret, $code, $at + 30, 0));
            $this->assertNull(Totp::step($secret, $code, $at + 60, 0));
        }
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', Totp::newSecret());
    }

    public function test_it_is_turned_on_with_a_code_and_paper_is_shown_once(): void
    {
        $shown = fn () => $this->get('/me/security')->assertOk();
        // The phone was proved long ago, so it is proved again first.
        $this->actingAs($this->owner)->post('/me/security/begin')->assertRedirect('/prove');
        $this->get('/prove')->assertInertia(fn (Page $page) => $page->component('accounts/second')->where('at', 'inside')->where('sms.sent', false));
        $this->post('/prove/send')->assertRedirect('/prove');
        $this->post('/prove', ['code' => '000000'])->assertSessionHasErrors('code');
        $this->post('/prove', ['code' => $this->sms->lastCode()])->assertRedirect();
        $this->post('/me/security/begin')->assertRedirect('/me/security');
        $secret = $shown()->inertiaProps('way.secret');
        $this->me();
        $this->assertStringNotContainsString($secret, (string) DB::table('user_keys')->value('secret'));

        $this->post('/me/security/on', ['code' => '123456'])->assertSessionHasErrors('code');
        $this->post('/me/security/on', ['code' => $this->now($secret)])->assertRedirect('/me/security')->assertSessionHasNoErrors();
        $page = $shown();
        $codes = $page->inertiaPage()['flash']['recovery_codes'];
        $this->assertCount(10, array_unique($codes));
        $page->assertInertia(fn (Page $page) => $page->where('on', true)->where('left', 10)->where('way', null));
        $shown()->assertInertia(fn (Page $page) => $page->missingFlash('recovery_codes'))->assertDontSee($secret)->assertDontSee($codes[0]);
        $this->me();
        $this->assertStringNotContainsString(str_replace('-', '', $codes[0]), (string) json_encode(DB::table('recovery_codes')->get()));
    }

    public function test_a_key_that_was_begun_is_not_left_lying_about(): void
    {
        $this->actingAs($this->owner)->withSession(['proved_at' => now()->getTimestamp()])->post('/me/security/begin')->assertRedirect('/me/security');
        $secret = $this->get('/me/security')->inertiaProps('way.secret');
        $this->assertNotNull($secret);
        // The person walks away and somebody else sits down.
        $this->travel(11)->minutes();
        $this->get('/me/security')->assertInertia(fn (Page $page) => $page->where('way', null))->assertDontSee($secret);
        $this->post('/me/security/on', ['code' => $this->now($secret)])->assertRedirect('/prove');
        // Much later the old one does not count even with a new proof.
        $this->travel(20)->minutes();
        $this->withSession(['proved_at' => now()->getTimestamp()])->get('/me/security')->assertInertia(fn (Page $page) => $page->where('way', null));
        $this->post('/me/security/on', ['code' => $this->now($secret)])->assertSessionHasErrors('code');
        $this->post('/me/security/begin');
        $this->assertNotSame($secret, $this->get('/me/security')->inertiaProps('way.secret'));
    }

    public function test_the_phone_alone_does_not_open_the_door_any_more(): void
    {
        $secret = $this->withKey($this->owner);
        $this->phone();
        $this->assertGuest();
        $this->get('/shops')->assertRedirect('/sign-in');
        $this->get('/sign-in/second')->assertOk()->assertInertia(fn (Page $page) => $page->where('at', 'sign-in')->where('lost', null))->assertDontSee($secret);
        foreach (['', 'abc', '000000', $this->now($secret, -2), $this->now($secret, 2)] as $wrong) {
            $this->post('/sign-in/second', ['code' => $wrong])->assertSessionHasErrors('code');
        }
        $this->assertGuest();
        $this->travel(16)->minutes();
        $this->post('/sign-in/second', ['code' => $this->now($secret)])->assertRedirect('/sign-in');
        $this->phone();
        $code = $this->now($secret);
        // Bangla digits and a gap are fine.
        $this->post('/sign-in/second', ['code' => strtr(substr($code, 0, 3).' '.substr($code, 3), array_combine(range('0', '9'), ['০', '১', '২', '৩', '৪', '৫', '৬', '৭', '৮', '৯']))])->assertRedirect('/shops')->assertSessionHasNoErrors();
        $this->assertAuthenticatedAs($this->owner);

        // The same code opens nothing twice, and neither does an older one.
        $this->out();
        $this->phone();
        foreach ([$code, $this->now($secret, -1)] as $used) {
            $this->post('/sign-in/second', ['code' => $used])->assertSessionHasErrors('code');
        }
        $this->travel(31)->seconds();
        $this->post('/sign-in/second', ['code' => $this->now($secret)])->assertRedirect('/shops');
    }

    public function test_guessing_is_slowed_for_the_person_and_not_for_one_visit(): void
    {
        $secret = $this->withKey($this->owner);
        for ($i = 0; $i < 5; $i++) {
            $this->phone();
            $this->post('/sign-in/second', ['code' => '000000'])->assertSessionHasErrors('code');
            $this->out();
            $this->travel(61)->seconds();
        }
        // The count does not lie in the memory, where somebody could push it out.
        Cache::flush();
        $this->phone();
        $this->post('/sign-in/second', ['code' => $this->now($secret)])->assertSessionHasErrors('code');
        $this->assertStringContainsString((string) __('auth.second_slow', ['minutes' => 10]), (string) json_encode(session('errors')?->all(), JSON_UNESCAPED_UNICODE));
        $this->assertGuest();
    }

    public function test_whoever_has_the_number_does_not_lock_the_owner_out(): void
    {
        $secret = $this->withKey($this->owner);
        for ($i = 0; $i < 6; $i++) {
            $this->phone();
            $this->post('/sign-in/second', ['code' => '000000'])->assertSessionHasErrors('code');
            $this->out();
            $this->travel(61)->seconds();
        }
        // With Google, and where somebody is signed in already, nobody has guessed.
        $this->withSession(['second.id' => $this->owner->id, 'second.way' => 'google', 'second.at' => now()->getTimestamp()]);
        $this->me();
        app(SecondStep::class)->check($this->owner->refresh(), $this->now($secret), 'google');
        $this->travel(31)->seconds();
        app(SecondStep::class)->check($this->owner->refresh(), $this->now($secret), SecondStep::INSIDE);
        $this->expectException(ValidationException::class);
        app(SecondStep::class)->check($this->owner->refresh(), $this->now($secret), 'phone');
    }

    public function test_a_code_from_paper_works_once(): void
    {
        $this->withKey($this->owner);
        $this->actingAs($this->owner)->withSession(['proved_at' => now()->getTimestamp()])->post('/me/security/codes')->assertRedirect('/me/security');
        $codes = $this->get('/me/security')->inertiaPage()['flash']['recovery_codes'];
        $this->out();
        $this->phone();
        $this->post('/sign-in/second', ['code' => strtolower($codes[3])])->assertRedirect('/shops');
        $this->get('/me/security')->assertInertia(fn (Page $page) => $page->where('left', 9));
        $this->out();
        $this->phone();
        $this->post('/sign-in/second', ['code' => $codes[3]])->assertSessionHasErrors('code');
        // New ones make the old paper worthless.
        $this->post('/sign-in/second', ['code' => $codes[4]])->assertRedirect('/shops');
        $this->post('/me/security/codes')->assertRedirect('/me/security');
        $this->out();
        $this->phone();
        $this->post('/sign-in/second', ['code' => $codes[5]])->assertSessionHasErrors('code');
    }

    public function test_a_lost_key_goes_away_after_three_days_with_a_word_each_day(): void
    {
        Queue::fake();
        $this->withKey($this->owner);
        $this->phone();
        $this->post('/sign-in/second/lost')->assertRedirect('/sign-in/second');
        // Pressed again: the time does not begin anew and no more messages go out.
        $this->post('/sign-in/second/lost');
        Queue::assertPushed(WarnOfLoss::class, 3);
        $this->post('/sign-in/second/without')->assertRedirect('/sign-in/second');
        $this->assertGuest();
        $this->out();

        $sent = count($this->sms->sent);
        foreach (Queue::pushed(WarnOfLoss::class) as $job) {
            $job->handle(app(Tenant::class), $this->sms);
        }
        $this->assertCount($sent + 3, $this->sms->sent);

        $this->travel(71)->hours();
        $this->phone();
        $this->get('/sign-in/second')->assertInertia(fn (Page $page) => $page->where('lost.over', false));
        $this->post('/sign-in/second/without')->assertRedirect('/sign-in/second');
        $this->assertGuest();
        $this->out();
        $this->travel(61)->minutes();
        $this->phone();
        $this->post('/sign-in/second/without')->assertRedirect('/shops');
        $this->assertAuthenticatedAs($this->owner);
        $this->me();
        $this->assertSame(0, UserKey::query()->count());
    }

    public function test_the_word_about_a_lost_key_goes_by_mail_too(): void
    {
        Queue::fake();
        $this->withKey($this->owner);
        $this->owner->update(['email' => 'rima@example.test']);
        $this->phone();
        $this->post('/sign-in/second/lost');
        $job = Queue::pushed(WarnOfLoss::class)->last();
        $this->assertInstanceOf(WarnOfLoss::class, $job);
        $post = Mail::mailer()->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $post);
        $sent = count($this->sms->sent);
        $job->handle(app(Tenant::class), $this->sms);
        $this->assertSame([1, $sent + 1], [$post->messages()->count(), count($this->sms->sent)]);
        $this->assertSame('rima@example.test', $post->messages()->first()?->getEnvelope()->getRecipients()[0]->getAddress());

        // The mail company is down and says the address back. The SMS goes, and the log holds no address.
        Mail::shouldReceive('raw')->once()->andThrow(new RuntimeException('550 rima@example.test unknown'));
        $log = Log::spy();
        $job->handle(app(Tenant::class), $this->sms);
        $this->assertCount($sent + 2, $this->sms->sent);
        $log->shouldHaveReceived('warning')->once()->withArgs(fn (string $said, array $with) => ! str_contains($said.json_encode($with), 'rima@'));
    }

    public function test_the_owner_sees_it_inside_and_stops_it(): void
    {
        Queue::fake();
        $secret = $this->withKey($this->owner);
        $this->phone();
        $this->post('/sign-in/second/lost');
        $this->out();
        $this->actingAs($this->owner)->get('/me/security')->assertInertia(fn (Page $page) => $page->whereNot('person.losing', null));
        $this->post('/me/security/keep')->assertRedirect();
        $this->get('/me/security')->assertInertia(fn (Page $page) => $page->where('person.losing', null));
        // Messages that were on their way say nothing now.
        $sent = count($this->sms->sent);
        foreach (Queue::pushed(WarnOfLoss::class) as $job) {
            $job->handle(app(Tenant::class), $this->sms);
        }
        $this->assertCount($sent, $this->sms->sent);
        $this->out();
        $this->travel(73)->hours();
        $this->phone();
        $this->post('/sign-in/second/without')->assertRedirect('/sign-in/second');
        // A right code ends the question too.
        $this->post('/sign-in/second/lost');
        $this->post('/sign-in/second', ['code' => $this->now($secret)])->assertRedirect('/shops');
        $this->me();
        $this->assertNull(UserKey::query()->sole()->lost_at);
    }

    public function test_a_computer_left_open_cannot_take_it_off(): void
    {
        $secret = $this->withKey($this->owner);
        // The website adds to this log and may not read what belongs to no shop.
        $written = [];
        DB::listen(function (QueryExecuted $query) use (&$written): void {
            if (str_starts_with($query->sql, 'insert into "audit_entries"')) {
                $written = [...$written, ...$query->bindings];
            }
        });
        $this->actingAs($this->owner);
        foreach (['off', 'codes', 'begin'] as $what) {
            $this->post("/me/security/$what")->assertRedirect('/prove');
        }
        // The phone is no way round for somebody who has the app.
        $this->post('/prove/send')->assertRedirect('/prove');
        $this->assertSame([], $this->sms->sent);
        $this->post('/prove', ['code' => $this->now($secret)])->assertRedirect()->assertSessionHasNoErrors();
        $this->travel(11)->minutes();
        $this->post('/me/security/off')->assertRedirect('/prove');
        $this->post('/prove', ['code' => $this->now($secret)]);
        $this->post('/me/security/off')->assertRedirect('/me/security');
        $this->me();
        $this->assertSame([0, 0], [UserKey::query()->count(), RecoveryCode::query()->count()]);
        $this->assertContains('person.second_off', $written);
    }

    public function test_signing_out_everywhere_else_ends_the_older_visits(): void
    {
        $this->actingAs($this->owner)->withSession(['signed_in_at' => now()->getTimestamp() - 3600])->post('/me/security/others')->assertRedirect('/prove');
        $this->withSession(['signed_in_at' => now()->getTimestamp() - 100, 'proved_at' => now()->getTimestamp()])->post('/me/security/others')->assertRedirect('/me/security');
        $this->get('/me/security')->assertOk();
        // Another device that came in before, and one whose visit is older than this rule.
        foreach ([['signed_in_at' => now()->getTimestamp() - 100], []] as $old) {
            $this->out();
            $this->actingAs($this->owner->refresh())->withSession($old)->get('/me/security')->assertRedirect('/sign-in');
        }
        $this->travel(2)->seconds();
        $this->out();
        $this->actingAs($this->owner)->withSession(['signed_in_at' => now()->getTimestamp()])->get('/me/security')->assertOk();
    }

    public function test_nobody_sees_or_changes_the_key_of_another_person(): void
    {
        $this->withKey($this->owner);
        app(Tenant::class)->actAs($this->person('+8801712000002', 'Rafi')->id);
        $this->assertSame([0, 0, 0], [UserKey::query()->count(), UserKey::query()->toBase()->update(['lost_at' => now()]), UserKey::query()->toBase()->delete()]);
        $this->expectException(QueryException::class);
        UserKey::query()->create(['user_id' => $this->owner->id, 'secret' => Totp::newSecret()]);
    }
}
