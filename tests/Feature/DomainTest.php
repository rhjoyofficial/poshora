<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Domains\Actions\AddDomain;
use App\Modules\Domains\Actions\RemoveDomain;
use App\Modules\Domains\Contracts\Dns;
use App\Modules\Domains\Contracts\DomainHost;
use App\Modules\Domains\Jobs\CheckOneDomain;
use App\Modules\Domains\Jobs\CloseOutside;
use App\Modules\Domains\Models\Domain;
use App\Modules\Domains\Outside\CloudflareDomainHost;
use App\Modules\Shops\Actions\SuggestAddresses;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Page;
use Tests\FakeDns;
use Tests\FakeDomainHost;
use Tests\TestCase;

final class DomainTest extends TestCase
{
    private FakeDns $dns;

    private FakeDomainHost $outside;

    private User $owner;

    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(Dns::class, $this->dns = new FakeDns);
        $this->app->instance(DomainHost::class, $this->outside = new FakeDomainHost);
        $this->owner = $this->person();
        $this->shop = $this->shop($this->owner);
    }

    /** A short address always means the admin site, also after a shop page was opened. */
    protected function prepareUrlForRequest($uri): string
    {
        return parent::prepareUrlForRequest(str_starts_with($uri, '/') ? config('app.url').$uri : $uri);
    }

    private function row(?Shop $shop = null): Domain
    {
        return app(Tenant::class)->run($shop ?? $this->shop, fn () => Domain::query()->sole());
    }

    private function look(?Shop $shop = null): void
    {
        $shop ??= $this->shop;
        CheckOneDomain::dispatchSync($shop->id, $this->row($shop)->id);
    }

    private function goLive(string $host = 'www.amardokan.com', string $typed = 'amardokan.com'): void
    {
        $this->dns->names[$host] = 'rongdhonu.go.poshora.test';
        $this->actingAs($this->owner)->post('/s/rongdhonu/address', ['domain' => $typed])->assertSessionHasNoErrors();
        $this->assertSame('live', $this->row()->state);
    }

    private function logged(string $action, ?Shop $shop = null): int
    {
        return app(Tenant::class)->run($shop ?? $this->shop, fn () => DB::table('audit_entries')->where('action', $action)->count());
    }

    public function test_the_free_address_opens_the_shop_without_a_session(): void
    {
        $answer = $this->get('http://rongdhonu.poshora.test/')->assertOk()->assertSee('Rongdhonu');
        $this->assertSame([], $answer->headers->getCookies());
        $this->get('http://RONGDHONU.poshora.test/')->assertOk();
    }

    public function test_names_that_belong_to_nobody_are_not_found(): void
    {
        foreach (['nobody.poshora.test', 'poshora.test', 'a.rongdhonu.poshora.test', 'evil.com', 'rongdhonu.poshora.test.evil.com', 'xn--rongdhonu.poshora.test'] as $host) {
            $this->get("http://$host/")->assertNotFound()->assertDontSee('Rongdhonu');
        }
    }

    public function test_admin_pages_do_not_exist_on_a_shop_name(): void
    {
        $this->actingAs($this->owner);

        foreach (['/sign-in', '/shops', '/s/rongdhonu', '/s/rongdhonu/staff'] as $path) {
            $answer = $this->get("http://rongdhonu.poshora.test$path")->assertNotFound();
            $this->assertSame([], $answer->headers->getCookies(), $path);
        }
        $this->post('http://rongdhonu.poshora.test/sign-in', ['phone' => '01712000001']);
        $this->assertCount(0, $this->sms->sent);
    }

    public function test_the_admin_cookie_is_for_the_admin_name_only(): void
    {
        foreach ($this->get('/sign-in')->headers->getCookies() as $cookie) {
            $this->assertNull($cookie->getDomain(), $cookie->getName());
        }
    }

    public function test_no_other_page_can_show_an_admin_page_inside_itself(): void
    {
        foreach (['/sign-in', '/nothing-here', '/shops'] as $path) {
            $answer = $this->get($path);
            $this->assertSame('DENY', $answer->headers->get('X-Frame-Options'), $path);
            $this->assertStringContainsString("frame-ancestors 'none'", (string) $answer->headers->get('Content-Security-Policy'), $path);
        }
    }

    public function test_a_closed_shop_is_not_found_and_a_paused_one_says_so(): void
    {
        app(Tenant::class)->run($this->shop, fn () => $this->shop->update(['status' => 'paused']));
        $this->get('http://rongdhonu.poshora.test/')->assertOk()->assertSee(__('shopfront.paused'));
        app(Tenant::class)->run($this->shop, fn () => $this->shop->update(['status' => 'closed']));
        $this->get('http://rongdhonu.poshora.test/')->assertNotFound();
    }

    public function test_a_domain_goes_live_after_its_record_is_seen(): void
    {
        $this->actingAs($this->owner)->post('/s/rongdhonu/address', ['domain' => 'amardokan.com'])->assertSessionHasNoErrors();
        $this->assertSame('waiting', $this->row()->state);
        $this->assertSame([], $this->outside->open, 'nothing is opened outside before the proof');
        $this->get('http://www.amardokan.com/')->assertNotFound();
        $this->get('/s/rongdhonu/address')->assertInertia(fn (Page $page) => $page->component('shops/domain')
            ->where('domain.records.0', ['type' => 'CNAME', 'name' => 'www', 'value' => 'rongdhonu.go.poshora.test', 'ok' => false, 'seen' => null, 'hidden' => false])
            ->where('domain.records.1.value', '192.0.2.10'));

        $this->dns->names['www.amardokan.com'] = 'rongdhonu.go.poshora.test';
        $this->outside->ready = false;
        $this->post('/s/rongdhonu/address/check');
        $this->assertSame('waiting', $this->row()->state, 'the certificate is not ready');
        $this->get('http://www.amardokan.com/')->assertNotFound();

        $this->outside->ready = true;
        $this->look();
        $this->assertSame('live', $this->row()->state);
        $this->get('http://www.amardokan.com/')->assertOk()->assertSee('Rongdhonu');
        $this->get('http://amardokan.com/a?b=1')->assertRedirect('http://www.amardokan.com/a?b=1');
        $forward = $this->get('http://rongdhonu.poshora.test/a')->assertRedirect('http://www.amardokan.com/a');
        $this->assertStringContainsString('private', (string) $forward->headers->get('Cache-Control'));
        $this->assertSame(1, $this->logged('domain.live'));
    }

    public function test_the_wrong_record_is_shown_to_the_owner(): void
    {
        $this->dns->names['www.amardokan.com'] = 'old-shop.example.net';
        $this->actingAs($this->owner)->post('/s/rongdhonu/address', ['domain' => 'amardokan.com']);
        $this->get('/s/rongdhonu/address')->assertInertia(fn (Page $page) => $page->where('domain.records.0.seen', 'old-shop.example.net')->where('domain.records.0.ok', false));

        $this->dns->names = [];
        $this->dns->addresses['www.amardokan.com'] = ['203.0.113.5'];
        $this->post('/s/rongdhonu/address/check');
        $this->get('/s/rongdhonu/address')->assertInertia(fn (Page $page) => $page->where('domain.records.0.hidden', true));
    }

    /** A thief types the name first and waits. The real owner still gets it. */
    public function test_typing_somebody_elses_domain_gains_nothing(): void
    {
        $thief = $this->person('+8801712000002', 'Thief');
        $bad = $this->shop($thief, 'thief-shop');
        $this->actingAs($thief)->post('/s/thief-shop/address', ['domain' => 'amardokan.com'])->assertSessionHasNoErrors();

        $this->goLive();
        $this->look($bad);

        $this->assertSame('waiting', $this->row($bad)->state);
        $this->get('http://www.amardokan.com/')->assertSee('Rongdhonu');
    }

    public function test_a_sold_domain_moves_to_the_new_owners_shop(): void
    {
        $this->goLive();
        $buyer = $this->person('+8801712000002', 'Nasrin');
        $new = $this->shop($buyer, 'nasrin-shop');

        $this->dns->names['www.amardokan.com'] = 'nasrin-shop.go.poshora.test';
        $this->actingAs($buyer)->post('/s/nasrin-shop/address', ['domain' => 'amardokan.com'])->assertSessionHasNoErrors();

        $this->assertSame('live', $this->row($new)->state);
        $this->assertSame(['failed', 'moved', null], [$this->row()->state, $this->row()->reason, $this->row()->outside_id]);
        $this->get('http://www.amardokan.com/')->assertSee('Nasrin-shop');

        // The old shop's log says it was lost, without naming the buyer.
        $line = app(Tenant::class)->run($this->shop, fn () => DB::table('audit_entries')->where('action', 'domain.lost')->sole());
        $this->assertNull($line->user_id);

        // The old owner cleans up. The new owner's domain must keep working.
        $this->actingAs($this->owner)->delete('/s/rongdhonu/address')->assertSessionHasNoErrors();
        $this->assertSame(['id-www.amardokan.com' => 'www.amardokan.com'], $this->outside->open);
    }

    public function test_a_late_close_does_not_switch_off_the_new_owner(): void
    {
        $this->goLive();
        $new = $this->shop($this->person('+8801712000002'), 'nasrin-shop');
        $this->dns->names['www.amardokan.com'] = 'nasrin-shop.go.poshora.test';
        app(Tenant::class)->run($new, fn () => app(AddDomain::class)('amardokan.com'));
        $this->look($new);

        // Sent when the old shop still had it, and done only now.
        CloseOutside::dispatchSync('id-www.amardokan.com', 'www.amardokan.com');
        $this->assertCount(1, $this->outside->open);
        $this->get('http://www.amardokan.com/')->assertSee('Nasrin-shop');

        app(Tenant::class)->run($new, fn () => app(RemoveDomain::class)($this->row($new)));
        $this->assertSame([], $this->outside->open);
    }

    public function test_the_old_shop_keeps_its_domain_until_the_new_one_is_open_outside(): void
    {
        $this->goLive();
        $new = $this->shop($this->person('+8801712000002'), 'nasrin-shop');
        $this->dns->names['www.amardokan.com'] = 'nasrin-shop.go.poshora.test';
        app(Tenant::class)->run($new, fn () => app(AddDomain::class)('amardokan.com'));

        $this->outside->down = true;
        $this->look($new);
        $this->assertSame(['live', 'waiting'], [$this->row()->state, $this->row($new)->state]);

        $this->outside->down = false;
        $this->look($new);
        $this->assertSame(['failed', 'live'], [$this->row()->state, $this->row($new)->state]);
    }

    public function test_a_domain_that_the_outside_service_lost_is_opened_again(): void
    {
        $this->goLive();
        $this->outside->open = [];
        $this->look();
        $this->assertSame('live', $this->row()->state);
        $this->assertCount(1, $this->outside->open);
    }

    public function test_claiming_does_nothing_for_a_row_of_another_shop(): void
    {
        $this->goLive();
        $id = $this->row()->id;
        $other = $this->shop($this->person('+8801712000002'), 'other-shop');

        app(Tenant::class)->run($other, fn () => DB::select('select claim_domain(?)', [$id]));
        $this->assertSame('live', $this->row()->state);
    }

    public function test_a_lost_domain_is_switched_off_after_three_looks_not_one(): void
    {
        $this->goLive();
        $this->dns->names = [];

        for ($i = 0; $i < 5; $i++) {
            $this->look();
        }
        $this->assertSame(['live', 1], [$this->row()->state, $this->row()->misses], 'five looks in one moment are one miss');
        $this->get('http://rongdhonu.poshora.test/')->assertOk();

        $this->travel(1)->hours();
        $this->look();
        $this->assertSame('live', $this->row()->state);
        $this->travel(1)->hours();
        $this->look();
        $this->assertSame(['failed', 'gone'], [$this->row()->state, $this->row()->reason]);
        $this->assertSame([], $this->outside->open);
        $this->get('http://www.amardokan.com/')->assertNotFound();
        $this->get('http://rongdhonu.poshora.test/')->assertOk();
        $this->assertSame(1, $this->logged('domain.lost'));

        // The record comes back, and nobody has to press anything.
        $this->dns->names['www.amardokan.com'] = 'rongdhonu.go.poshora.test';
        $this->assertNotNull($this->row()->next_check_at);
        $this->look();
        $this->assertSame(['live', null], [$this->row()->state, $this->row()->reason]);
        $this->get('http://www.amardokan.com/')->assertOk();
    }

    /** @return array{Shop, User} a second shop that also typed amardokan.com */
    private function rival(): array
    {
        $user = $this->person('+8801712000002', 'Nasrin');
        $shop = $this->shop($user, 'nasrin-shop');
        app(Tenant::class)->run($shop, fn () => app(AddDomain::class)('amardokan.com'));

        return [$shop, $user];
    }

    public function test_an_old_answer_does_not_take_the_name_back(): void
    {
        $this->goLive();
        [$new] = $this->rival();
        $this->dns->names['www.amardokan.com'] = 'nasrin-shop.go.poshora.test';
        $this->look($new);
        $this->assertSame(['failed', 'live'], [$this->row()->state, $this->row($new)->state]);

        // The old owner presses the button while a cache still says the old thing.
        $this->dns->names['www.amardokan.com'] = 'rongdhonu.go.poshora.test';
        $this->dns->settled['www.amardokan.com'] = 'nasrin-shop.go.poshora.test';
        $this->actingAs($this->owner)->post('/s/rongdhonu/address/check')->assertRedirect();
        $this->assertSame(['waiting', 'live'], [$this->row()->state, $this->row($new)->state]);

        // The domain's own servers do not agree yet: nothing moves.
        $this->dns->settled['www.amardokan.com'] = null;
        $this->post('/s/rongdhonu/address/check');
        $this->assertSame(0, $this->logged('domain.lost', $new));
        $this->get('http://www.amardokan.com/')->assertSee('Nasrin-shop');
    }

    public function test_a_slow_check_does_not_take_the_name_from_a_newer_one(): void
    {
        $this->actingAs($this->owner)->post('/s/rongdhonu/address', ['domain' => 'amardokan.com']);
        [$new] = $this->rival();

        $this->dns->names['www.amardokan.com'] = 'rongdhonu.go.poshora.test';
        $this->dns->then = function () use ($new): void {
            $this->dns->names['www.amardokan.com'] = 'nasrin-shop.go.poshora.test';
            $this->look($new);
            app(Tenant::class)->enter($this->shop);
        };
        $this->look();

        $this->assertSame(['waiting', 'live'], [$this->row()->state, $this->row($new)->state]);
        $this->assertSame(0, $this->logged('domain.lost', $new));
    }

    public function test_a_name_that_was_lost_by_mistake_comes_back_by_itself(): void
    {
        $this->goLive();
        [$new] = $this->rival();
        $this->dns->names['www.amardokan.com'] = 'nasrin-shop.go.poshora.test';
        $this->look($new);
        $this->assertSame('failed', $this->row()->state);
        $this->assertTrue($this->row()->next_check_at?->isFuture());

        $this->dns->names['www.amardokan.com'] = 'rongdhonu.go.poshora.test';
        $this->look();
        $this->assertSame(['live', 'failed'], [$this->row()->state, $this->row($new)->state]);

        // Not for ever: after seven days without the record it is given up, and still says why.
        $this->travel(8)->days();
        $this->look($new);
        $this->assertSame(['failed', 'moved', null], [$this->row($new)->state, $this->row($new)->reason, $this->row($new)->next_check_at]);
    }

    public function test_a_certificate_that_never_comes_ends_the_wait(): void
    {
        $this->dns->names['www.amardokan.com'] = 'rongdhonu.go.poshora.test';
        $this->outside->ready = false;
        $this->actingAs($this->owner)->post('/s/rongdhonu/address', ['domain' => 'amardokan.com']);
        $this->assertCount(1, $this->outside->open);

        $this->travel(8)->days();
        $this->look();
        $this->assertSame(['failed', 'certificate', null], [$this->row()->state, $this->row()->reason, $this->row()->next_check_at]);
        $this->assertSame([], $this->outside->open);
    }

    public function test_one_bad_look_does_not_end_the_wait_and_the_reason_stays_right(): void
    {
        $this->dns->names['www.amardokan.com'] = 'rongdhonu.go.poshora.test';
        $this->outside->ready = false;
        $this->actingAs($this->owner)->post('/s/rongdhonu/address', ['domain' => 'amardokan.com']);

        $this->travel(8)->days();
        $this->dns->silent = true;
        $this->look();
        $this->assertSame('waiting', $this->row()->state);
        $this->assertCount(1, $this->outside->open);
        $this->look();
        $this->assertSame(['failed', 'certificate'], [$this->row()->state, $this->row()->reason]);
    }

    public function test_buyers_are_not_sent_to_a_domain_whose_certificate_broke(): void
    {
        $this->goLive();
        $this->get('http://rongdhonu.poshora.test/')->assertRedirect();
        $this->outside->ready = false;
        $this->look();
        $this->get('http://rongdhonu.poshora.test/')->assertOk();
        $this->assertSame('live', $this->row()->state);
    }

    public function test_a_name_opened_outside_but_never_written_down_is_closed_too(): void
    {
        $this->diesAfterOpening();
        $this->delete('/s/rongdhonu/address')->assertSessionHasNoErrors();
        $this->assertSame([], $this->outside->open);
    }

    public function test_a_name_never_written_down_is_also_closed_when_the_wait_ends(): void
    {
        $this->diesAfterOpening();
        unset($this->dns->names['www.amardokan.com']);
        $this->travel(8)->days();
        $this->look();
        $this->assertSame(['failed', 'late'], [$this->row()->state, $this->row()->reason]);
        $this->assertSame([], $this->outside->open);
    }

    /** The name is open outside, but the server stopped before the id was saved. */
    private function diesAfterOpening(): void
    {
        $this->dns->names['www.amardokan.com'] = 'rongdhonu.go.poshora.test';
        $this->outside->down = true;
        $this->actingAs($this->owner)->post('/s/rongdhonu/address', ['domain' => 'amardokan.com']);
        $this->outside->down = false;
        $this->outside->open('www.amardokan.com');
        $this->assertNull($this->row()->outside_id);
    }

    public function test_typing_and_removing_a_name_does_not_close_one_that_is_not_ours(): void
    {
        $this->outside->open('www.our-other-site.com');
        $this->actingAs($this->owner)->post('/s/rongdhonu/address', ['domain' => 'our-other-site.com']);
        $this->delete('/s/rongdhonu/address')->assertSessionHasNoErrors();
        $this->assertCount(1, $this->outside->open);
    }

    public function test_a_name_the_outside_service_refuses_ends_the_wait(): void
    {
        $this->dns->names['www.amardokan.com'] = 'rongdhonu.go.poshora.test';
        $this->outside->down = true;
        $this->actingAs($this->owner)->post('/s/rongdhonu/address', ['domain' => 'amardokan.com']);
        $this->travel(8)->days();
        $this->look();
        $this->assertSame(['failed', 'refused'], [$this->row()->state, $this->row()->reason]);
        $this->assertNull($this->row()->next_check_at);
    }

    public function test_servers_that_never_agree_are_not_called_a_certificate_problem(): void
    {
        $this->goLive();
        [$new] = $this->rival();
        $this->dns->names['www.amardokan.com'] = 'nasrin-shop.go.poshora.test';
        $this->dns->settled['www.amardokan.com'] = null;
        $this->travel(8)->days();
        $this->look($new);
        $this->assertSame(['failed', 'late'], [$this->row($new)->state, $this->row($new)->reason]);
    }

    public function test_removing_a_name_that_was_only_typed_leaves_the_real_owner_alone(): void
    {
        $this->goLive();
        [$new, $user] = $this->rival();
        $this->actingAs($user)->delete('/s/nasrin-shop/address')->assertSessionHasNoErrors();
        $this->assertCount(1, $this->outside->open);
        $this->get('http://www.amardokan.com/')->assertSee('Rongdhonu');
    }

    public function test_a_name_that_was_not_opened_outside_cannot_be_claimed(): void
    {
        $this->goLive();
        [$new] = $this->rival();
        app(Tenant::class)->run($new, fn () => DB::select('select claim_domain(?)', [Domain::query()->sole()->id]));
        $this->assertSame('live', $this->row()->state);
    }

    public function test_the_first_part_of_our_own_target_is_not_a_shop_address(): void
    {
        config(['poshora.domains.target' => 'connect.poshora.test']);
        $this->assertFalse(SuggestAddresses::isAllowed('connect'));
        $this->assertTrue(SuggestAddresses::isAllowed('connected'));
    }

    public function test_silence_is_not_a_miss(): void
    {
        $this->goLive();
        $this->dns->silent = true;
        for ($i = 0; $i < 5; $i++) {
            $this->look();
        }
        $this->assertSame(['live', 0], [$this->row()->state, $this->row()->misses]);
    }

    public function test_trouble_outside_is_not_a_miss_and_does_not_break_the_page(): void
    {
        $this->dns->names['www.amardokan.com'] = 'rongdhonu.go.poshora.test';
        $this->outside->down = true;
        $this->actingAs($this->owner)->post('/s/rongdhonu/address', ['domain' => 'amardokan.com'])->assertRedirect();
        $this->get('/s/rongdhonu/address')->assertOk()->assertInertia(fn (Page $page) => $page->where('domain.trouble', true)->where('domain.state', 'waiting'));

        $this->outside->down = false;
        $this->post('/s/rongdhonu/address/check');
        $this->assertSame('live', $this->row()->state);
    }

    public function test_waiting_ends_after_seven_days_and_can_start_again(): void
    {
        $this->actingAs($this->owner)->post('/s/rongdhonu/address', ['domain' => 'amardokan.com']);
        $this->travel(8)->days();
        $this->look();
        $this->assertSame(['failed', 'late'], [$this->row()->state, $this->row()->reason]);

        $this->dns->names['www.amardokan.com'] = 'rongdhonu.go.poshora.test';
        $this->actingAs($this->owner)->post('/s/rongdhonu/address/check');
        $this->assertSame('live', $this->row()->state);
    }

    public function test_the_clock_hands_out_due_names_once(): void
    {
        $this->actingAs($this->owner)->post('/s/rongdhonu/address', ['domain' => 'amardokan.com']);
        app(Tenant::class)->run($this->shop, fn () => Domain::query()->update(['next_check_at' => now()->subMinute()]));
        app(Tenant::class)->forget();

        $this->assertCount(1, DB::select('select * from domains_due(100)'));
        $this->assertCount(0, DB::select('select * from domains_due(100)'));

        $this->dns->names['www.amardokan.com'] = 'rongdhonu.go.poshora.test';
        app(Tenant::class)->run($this->shop, fn () => Domain::query()->update(['next_check_at' => now()->subMinute()]));
        app(Tenant::class)->forget();
        Artisan::call('schedule:test', ['--name' => 'check-domains']);
        $this->assertSame('live', $this->row()->state);
    }

    public function test_removing_a_domain_closes_it_outside(): void
    {
        $this->goLive();
        $this->delete('/s/rongdhonu/address')->assertSessionHasNoErrors();
        $this->assertSame([], $this->outside->open);
        $this->get('http://www.amardokan.com/')->assertNotFound();
        $this->get('http://rongdhonu.poshora.test/')->assertOk();
        $this->assertSame(1, $this->logged('domain.removed'));
    }

    public function test_wrong_and_second_domains_are_refused(): void
    {
        $this->actingAs($this->owner);
        foreach (['dokan', 'rongdhonu.poshora.test', '10.0.0.1'] as $typed) {
            $this->post('/s/rongdhonu/address', ['domain' => $typed])->assertSessionHasErrors('domain');
        }
        $this->post('/s/rongdhonu/address', ['domain' => 'amardokan.com'])->assertSessionHasNoErrors();
        $this->post('/s/rongdhonu/address', ['domain' => 'second.com'])->assertSessionHasErrors('domain');
        $this->assertSame('www.amardokan.com', $this->row()->host);
    }

    public function test_only_the_owner_can_touch_the_address(): void
    {
        $manager = $this->person('+8801712000002');
        $this->seat($this->shop, $manager, Role::Manager);
        $stranger = $this->person('+8801712000003');

        foreach ([[$manager, 403], [$stranger, 404]] as [$user, $status]) {
            $this->actingAs($user);
            $this->get('/s/rongdhonu/address')->assertStatus($status);
            $this->post('/s/rongdhonu/address', ['domain' => 'amardokan.com'])->assertStatus($status);
            $this->post('/s/rongdhonu/address/check')->assertStatus($status);
            $this->delete('/s/rongdhonu/address')->assertStatus($status);
        }
    }

    public function test_cloudflare_is_ready_only_when_name_and_certificate_are(): void
    {
        $host = new CloudflareDomainHost('token', 'zone');
        $base = 'https://api.cloudflare.com/client/v4/zones/zone/custom_hostnames';

        Http::fake([
            "$base/half" => Http::response(['result' => ['status' => 'active', 'ssl' => ['status' => 'pending_validation']]]),
            "$base/full" => Http::response(['result' => ['status' => 'active', 'ssl' => ['status' => 'active']]]),
            "$base/stuck" => Http::response(['result' => ['status' => 'active', 'ssl' => ['status' => 'validation_timed_out']]]),
            "$base/lost" => Http::response([], 404),
            "$base?hostname=www.b.com" => Http::response(['result' => [['id' => 'old', 'hostname' => 'www.b.com']]]),
            $base => fn ($request) => $request['hostname'] === 'www.b.com'
                ? Http::response(['errors' => [['code' => 1406]]], 400)
                : Http::response(['result' => ['id' => 'new']], 201),
        ]);

        $this->assertFalse($host->isReady('half'));
        $this->assertTrue($host->isReady('full'));
        Http::assertNotSent(fn ($request) => $request->method() === 'PATCH');
        $this->assertFalse($host->isReady('stuck'));
        Http::assertSent(fn ($request) => $request->method() === 'PATCH' && $request['ssl']['method'] === 'http');
        $this->assertSame('new', $host->open('www.a.com'));
        $this->assertSame('old', $host->open('www.b.com'), 'a name that is there already gives its id');
        $this->assertNull($host->isReady('lost'));
        $host->close('lost');
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer token'));
    }
}
