<?php

namespace Tests\Feature;

use App\Modules\AdMaking\AdMaker;
use App\Modules\AdMaking\Jobs\MakeAd;
use App\Modules\AdMaking\Making;
use App\Modules\AdMaking\Models\MadeAd;
use App\Modules\AdMaking\Models\MakerAccount;
use App\Modules\Ads\Models\Campaign;
use App\Modules\Design\Adverts;
use App\Modules\Design\Amounts;
use App\Modules\Design\Jobs\WorkOnWish;
use App\Modules\Design\Models\Turn;
use App\Modules\Shopfront\Library;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shopfront\Models\ShopPicture;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Writing\PracticeWriter;
use App\Modules\Writing\Writer;
use App\Support\Tenancy\Tenant;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Page;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\PlanCase;

/** Ads in the account of the seller: only what was seen and pressed, once, and always switched off. */
final class MadeAdTest extends PlanCase
{
    private const HOME = '/s/rongdhonu/made-ads';

    private const KEY = 'EAAGm0PX4ZCpsBAKZCZBtest0123456789abcdef';

    /** Whether the other side behaves badly. */
    private bool $odd = true;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('photos');
        config(['poshora.ads.make' => 'practice']);
        $this->app->forgetInstance(AdMaker::class);
        $this->actingAs($this->owner);
    }

    private function real(): void
    {
        config(['poshora.ads.make' => 'real']);
        $this->app->forgetInstance(AdMaker::class);
    }

    /** @param array<string, mixed> $other */
    private function account(array $other = []): MakerAccount
    {
        $this->enter();

        return MakerAccount::query()->create($other + ['code' => '1234567', 'name' => 'Rongdhonu', 'currency' => 'BDT', 'secret' => self::KEY, 'key_end' => 'cdef', 'pages' => [['id' => '100200300', 'name' => 'Rongdhonu']], 'page_id' => '100200300']);
    }

    private function picture(): ShopPicture
    {
        $this->enter();

        $this->assertNotNull(app(Library::class)->add(UploadedFile::fake()->image('ad.jpg', 1080, 1350)));

        return ShopPicture::query()->orderByDesc('id')->firstOrFail();
    }

    /**
     * @param  array<string, mixed>  $other
     * @return array<string, mixed>
     */
    private function typed(array $other = []): array
    {
        return $other + ['picture' => $this->picture()->id, 'text' => 'A red saree for Eid', 'day' => '300', 'days' => 5, 'place' => 'dhaka', 'age_from' => 20, 'age_to' => 45];
    }

    private function draft(): MadeAd
    {
        $this->post(self::HOME, ['product' => $this->saree->product_id])->assertSessionHasNoErrors()->assertRedirect();
        $this->enter();

        return MadeAd::query()->orderByDesc('id')->firstOrFail();
    }

    /** @param array<string, mixed> $typed */
    private function pressed(array $typed = []): MadeAd
    {
        $ad = $this->draft();
        $this->post(self::HOME."/$ad->id", ['press' => true] + $this->typed($typed))->assertRedirect()->assertSessionHasNoErrors();

        return $this->now($ad);
    }

    private function work(MadeAd $ad): MadeAd
    {
        app(Tenant::class)->forget();
        app()->call([new MakeAd($this->shop->id, $ad->id), 'handle']);

        return $this->now($ad);
    }

    private function now(MadeAd $ad): MadeAd
    {
        $this->enter();

        return MadeAd::query()->findOrFail($ad->id);
    }

    public function test_the_owner_joins_the_account_and_nobody_sees_the_key_again(): void
    {
        $type = fn (string $key, ?string $rate = null, string $code = 'act_1234567') => $this->post(self::HOME.'/account', ['code' => $code, 'keys' => ['token' => $key], 'rate' => $rate]);
        $type(self::KEY.'refused')->assertSessionHasErrors('keys.token');
        $type(self::KEY.'closed')->assertSessionHasErrors('code');
        $type(self::KEY.'dollar')->assertSessionHasErrors('rate');
        $type(self::KEY.'dollar', '12')->assertSessionHasErrors('rate');
        Carbon::setTestNow('2027-03-20 12:02:00');
        $type('short')->assertSessionHasErrors('keys.token');
        $type(self::KEY, null, '12a')->assertSessionHasErrors('code');
        $this->enter();
        $this->assertNull(MakerAccount::mine());

        $type(self::KEY.'dollartwo', '122.50')->assertRedirect()->assertSessionHasNoErrors();
        $this->enter();
        $mine = MakerAccount::query()->firstOrFail();
        $this->assertSame(['1234567', 'USD', '122.5000', null, false], [$mine->code, $mine->currency, $mine->rate, $mine->page_id, $mine->isReady()]);
        $this->assertStringNotContainsString(self::KEY, (string) DB::table('maker_accounts')->value('secret'));
        $page = $this->get(self::HOME)->assertOk()->assertInertia(fn (Page $page) => $page->component('ads/index')->where('account.key_end', 'rtwo')->where('account.page', null)->has('account.pages', 2)->where('is_owner', true));
        $this->assertStringNotContainsString(self::KEY, (string) $page->getContent());
        $this->post(self::HOME.'/account/page', ['page' => '999999'])->assertNotFound();
        $this->post(self::HOME.'/account/page', ['page' => '100200301'])->assertRedirect()->assertSessionHasNoErrors();
        $this->enter();
        $this->assertSame('100200301', MakerAccount::query()->value('page_id'));
        $this->assertSame(['ad_making.joined'], DB::table('audit_entries')->where('action', 'like', 'ad_making%')->pluck('action')->all());
        $this->delete(self::HOME.'/account')->assertRedirect();
        $this->enter();
        $this->assertNull(MakerAccount::mine());
    }

    public function test_only_the_owner_gives_the_key_and_only_people_of_the_look_make_ads(): void
    {
        $this->account();
        $manager = $this->person('+8801712000005', 'Rina');
        $this->seat($this->shop, $manager, Role::Manager);
        $this->actingAs($manager)->post(self::HOME.'/account', ['code' => '1234567', 'keys' => ['token' => self::KEY]])->assertForbidden();
        $this->delete(self::HOME.'/account')->assertForbidden();
        $this->post(self::HOME.'/account/page', ['page' => '100200300'])->assertForbidden();
        $this->get(self::HOME)->assertOk()->assertInertia(fn (Page $page) => $page->where('is_owner', false)->where('known', null));
        $this->draft();

        $packer = $this->person('+8801712000006', 'Babul');
        $this->enter();
        $this->seat($this->shop, $packer, Role::Packer);
        $this->actingAs($packer)->get(self::HOME)->assertForbidden();
        $this->post(self::HOME, ['product' => $this->saree->product_id])->assertForbidden();
    }

    public function test_an_ad_is_made_out_of_exactly_what_was_pressed(): void
    {
        $this->account(['currency' => 'USD', 'rate' => '122.5']);
        $ad = $this->pressed();
        Queue::assertPushed(MakeAd::class, 1);
        $this->assertSame('asked', $ad->state);
        $frozen = $ad->frozen ?? $this->fail('Nothing was kept.');
        // 300 taka at 122.5 are 2.4489 dollars: never more than was said.
        $this->assertSame(244, $frozen['set']['daily_budget']);
        $this->assertSame('2027-03-25T14:00:00+0000', $frozen['set']['end_time']);
        $this->assertSame([20, 45, 0], [$frozen['set']['targeting']['age_min'], $frozen['set']['targeting']['age_max'], $frozen['set']['targeting']['targeting_automation']['advantage_audience']]);
        $this->assertSame(40, $frozen['set']['targeting']['geo_locations']['custom_locations'][0]['radius']);
        $this->assertSame(['PAUSED', 'PAUSED', 'PAUSED'], [$frozen['campaign']['status'], $frozen['set']['status'], $frozen['ad']['status']]);
        $this->assertStringNotContainsString('ACTIVE', (string) json_encode($frozen));
        $link = $frozen['creative']['object_story_spec']['link_data'];
        $this->assertStringContainsString('rongdhonu', $link['link']);
        $this->assertStringEndsWith("/product/{$this->saree->product_id}", $link['link']);
        $this->assertSame('A red saree for Eid', $link['message']);

        $done = $this->work($ad);
        $this->assertSame(['made', null, false, false], [$done->state, $done->why, $done->was_on, $done->differs]);
        $this->assertSame([$done->campaign_no], Campaign::query()->where('place', 'meta')->pluck('outside_id')->all());
        $this->assertSame($done->toArray(), $this->work($ad)->toArray());
        $this->get(self::HOME."/$ad->id")->assertOk()->assertInertia(fn (Page $page) => $page->component('ads/one')->where('ad.state', 'made')->where('ad.there', fn (string $url) => str_contains($url, (string) $done->campaign_no)));
    }

    public function test_what_got_no_answer_is_asked_again_with_the_same_key_and_the_same_words(): void
    {
        $this->real();
        $this->account();
        $asked = [];
        Http::fake(function (Request $request) use (&$asked) {
            $path = (string) preg_replace('~^.*/v27.0~', '', strtok($request->url(), '?') ?: '');
            $asked[] = [$request->method(), $path, $request->header('X-Client-Idempotent-Key')[0] ?? null, $request->method() === 'GET' ? null : $request->data()];

            return match (true) {
                $this->odd && str_ends_with($path, '/adsets') => Http::response(['error' => ['code' => 2, 'is_transient' => true]], 500),
                str_ends_with($path, '/adimages') => Http::response(['images' => ['bytes' => ['hash' => str_repeat('a', 32)]]]),
                str_ends_with($path, '/campaigns') => Http::response(['id' => '90001']),
                str_ends_with($path, '/adsets') => Http::response(['id' => '90002']),
                str_ends_with($path, '/adcreatives') => Http::response(['id' => '90003']),
                str_ends_with($path, '/ads') => Http::response(['id' => '90004']),
                str_ends_with($path, '/90002') => Http::response(['daily_budget' => '30000', 'end_time' => '2027-03-25T20:00:00+0600']),
                default => Http::response(['90001' => ['status' => 'PAUSED'], '90002' => ['status' => 'PAUSED'], '90004' => ['status' => 'PAUSED']]),
            };
        });
        $ad = $this->work($this->pressed());
        $this->assertSame(['asked', '90001', null, 1], [$ad->state, $ad->campaign_no, $ad->set_no, $ad->tries]);
        // Not before its time.
        $this->work($ad);
        $this->assertCount(3, $asked);

        $this->odd = false;
        Carbon::setTestNow('2027-03-20 12:03:00');
        $ad = $this->work($ad);
        $this->assertSame(['made', '90002', '90003', '90004', false, false], [$ad->state, $ad->set_no, $ad->creative_no, $ad->ad_no, $ad->was_on, $ad->differs]);
        $sets = array_values(array_filter($asked, fn (array $one) => str_ends_with($one[1], '/adsets')));
        $this->assertCount(2, $sets);
        $this->assertSame($sets[0], $sets[1]);
        $this->assertSame("$ad->once_key-set", $sets[0][2]);
        $this->assertSame('90001', $sets[0][3]['campaign_id'] ?? null);
        $this->assertCount(1, array_filter($asked, fn (array $one) => str_ends_with($one[1], '/campaigns')));
        foreach ($asked as [$how, $path, , $body]) {
            $this->assertStringNotContainsString('ACTIVE', (string) json_encode($body), "$how $path");
        }
        $creative = array_find($asked, fn (array $one) => str_ends_with($one[1], '/adcreatives'));
        $this->assertSame(str_repeat('a', 32), $creative[3]['object_story_spec']['link_data']['image_hash'] ?? null);
        // They take no WebP.
        $picture = array_find($asked, fn (array $one) => str_ends_with($one[1], '/adimages'));
        $this->assertSame("\xFF\xD8\xFF", substr((string) base64_decode($picture[3]['bytes'] ?? '', true), 0, 3));
    }

    public function test_what_stands_switched_on_there_is_switched_off_and_the_owner_is_told(): void
    {
        $this->real();
        $this->account();
        $on = true;
        $off = [];
        Http::fake(function (Request $request) use (&$on, &$off) {
            $path = (string) strtok($request->url(), '?');
            if ($request->method() === 'POST' && preg_match('~/(9000\d)$~', $path, $found) === 1) {
                $off[] = [$found[1], $request->data()];
                $on = false;

                return Http::response(['success' => true]);
            }

            return match (true) {
                str_ends_with($path, '/adimages') => Http::response(['images' => ['bytes' => ['hash' => str_repeat('a', 32)]]]),
                str_ends_with($path, '/campaigns') => Http::response(['id' => '90001']),
                str_ends_with($path, '/adsets') => Http::response(['id' => '90002']),
                str_ends_with($path, '/adcreatives') => Http::response(['id' => '90003']),
                str_ends_with($path, '/ads') => Http::response(['id' => '90004']),
                str_ends_with($path, '/90002') => Http::response(['daily_budget' => '99900', 'end_time' => '2027-03-25T20:00:00+0600']),
                default => Http::response(['90001' => ['status' => 'PAUSED'], '90002' => ['status' => 'PAUSED'], '90004' => ['status' => $on ? 'ACTIVE' : 'PAUSED']]),
            };
        });
        $ad = $this->work($this->pressed());
        $this->assertSame(['made', true, true], [$ad->state, $ad->was_on, $ad->differs]);
        $this->assertSame([['90004', ['status' => 'PAUSED']]], $off);
        $this->assertCount(1, $this->sms->sent);
        $this->assertStringContainsString('Meta', $this->sms->sent[0]['text'] ?? '');
    }

    /**
     * Meta as it may be on a bad day.
     *
     * @param  array<int, string>  $status  by number
     * @param  \Closure(string): (int|null)  $bad  the status of a bad answer to what was asked
     */
    private function meta(array &$status, \Closure $bad): void
    {
        $this->real();
        $this->account();
        Http::fake(function (Request $request) use (&$status, $bad) {
            $path = (string) strtok($request->url(), '?');
            $last = basename($path);
            $what = ($request->method() === 'POST' ? 'make ' : 'read ').(str_ends_with($path, '.0') || $request->method() === 'GET' && str_contains($request->url(), 'ids=') ? 'parts' : $last);
            $code = $bad($what);
            if ($code !== null) {
                return Http::response(['error' => ['code' => $code === 400 ? 100 : 2, 'is_transient' => $code !== 400]], $code);
            }
            $new = ['campaigns' => '90001', 'adsets' => '90002', 'adcreatives' => '90003', 'ads' => '90004'][$last] ?? null;
            if ($request->method() === 'POST' && $new === null && $last !== 'adimages') {
                $status[(int) $last] = 'PAUSED';

                return Http::response(['success' => true]);
            }

            return match (true) {
                $last === 'adimages' => Http::response(['images' => ['bytes' => ['hash' => str_repeat('a', 32)]]]),
                $new !== null => Http::response(['id' => $new]),
                $last === '90002' => Http::response(['daily_budget' => '30000', 'end_time' => '2027-03-25T20:00:00+0600']),
                default => Http::response(array_map(fn (string $one) => ['status' => $one], array_intersect_key($status, array_flip(explode(',', (string) ($request->data()['ids'] ?? '')))))),
            };
        });
    }

    private function later(MadeAd $ad, int $minutes): MadeAd
    {
        Carbon::setTestNow(now()->addMinutes($minutes));

        return $this->work($ad);
    }

    /** @return array<string, array{int}> */
    public static function answers(): array
    {
        return ['no answer' => [503], 'a refusal' => [400]];
    }

    #[DataProvider('answers')]
    public function test_what_can_not_be_switched_off_is_told_at_once_and_tried_until_it_is_off(int $code): void
    {
        $status = [90001 => 'ACTIVE', 90002 => 'PAUSED', 90004 => 'ACTIVE'];
        $this->odd = true;
        $tried = [];
        $this->meta($status, function (string $what) use ($code, &$tried): ?int {
            str_starts_with($what, 'make 9') && $tried[] = $what;

            return $this->odd && str_starts_with($what, 'make 9') ? $code : null;
        });
        $ad = $this->work($this->pressed());
        // Both were tried, although the first one failed.
        $this->assertSame(['make 90001', 'make 90004'], array_values(array_unique($tried)));
        $this->assertSame(['asked', true, false, 'on'], [$ad->state, $ad->was_on, $ad->seen_off, $ad->told]);
        $this->assertCount(1, $this->sms->sent);
        $this->get(self::HOME."/$ad->id")->assertInertia(fn (Page $page) => $page->where('ad.was_on', true)->where('ad.seen_off', false));
        foreach (range(1, 6) as $n) {
            $ad = $this->later($ad, 15);
        }
        $this->assertSame(['failed', 'away', 'ACTIVE'], [$ad->state, $ad->why, $status[90001]]);
        $this->assertNotNull($ad->look_at);
        $this->assertCount(1, $this->sms->sent);
        // It is over, but not forgotten.
        $this->odd = false;
        $ad = $this->later($ad, 15);
        $this->assertSame(['failed', true, 'off', null, 'PAUSED', 'PAUSED'], [$ad->state, $ad->seen_off, $ad->told, $ad->look_at, $status[90001], $status[90004]]);
        $this->assertCount(2, $this->sms->sent);
        $this->assertNotSame($this->sms->sent[0]['text'] ?? '', $this->sms->sent[1]['text'] ?? '');
    }

    public function test_one_that_was_not_finished_is_looked_at_too_and_only_then_called_switched_off(): void
    {
        $status = [90001 => 'PAUSED', 90002 => 'ACTIVE'];
        $this->meta($status, fn (string $what): ?int => $what === 'make adcreatives' ? 400 : null);
        $ad = $this->work($this->pressed());
        $this->assertSame(['failed', 'refused', false, false], [$ad->state, $ad->why, $ad->was_on, $ad->seen_off]);
        DB::table('made_ads')->where('id', $ad->id)->update(['look_at' => DB::raw("now() - interval '1 minute'")]);
        app(Tenant::class)->forget();
        $this->assertSame([$ad->id], array_column(DB::select('select * from ads_to_make(10)'), 'id'));
        $ad = $this->later($ad, 1);
        $this->assertSame([true, true, 'off', null, 'PAUSED'], [$ad->was_on, $ad->seen_off, $ad->told, $ad->look_at, $status[90002]]);
        $this->assertCount(1, $this->sms->sent);
        // After a day nobody looks any more.
        $this->enter();
        $ad->update(['look_at' => now(), 'seen_off' => false]);
        $ad = $this->later($ad, 60 * 25);
        $this->assertSame([null, false], [$ad->look_at, $ad->seen_off]);
    }

    public function test_what_the_owner_heard_last_is_true_also_when_it_comes_on_again(): void
    {
        $this->odd = false;
        $status = [90001 => 'ACTIVE', 90002 => 'PAUSED'];
        $this->meta($status, fn (string $what): ?int => $what === 'make adcreatives' || ($this->odd && str_starts_with($what, 'make 9')) ? 400 : null);
        $ad = $this->later($this->work($this->pressed()), 1);
        $this->assertSame(['off', null, 1], [$ad->told, $ad->look_at, count($this->sms->sent)]);
        // Somebody over there puts it on again before the next look.
        $this->odd = true;
        $status[90001] = 'ACTIVE';
        $this->enter();
        $ad->update(['look_at' => now()]);
        $ad = $this->later($ad, 1);
        $this->assertSame(['on', false, 2], [$ad->told, $ad->seen_off, count($this->sms->sent)]);
        $this->assertNotNull($ad->look_at);
        // Each change is told, but not for ever.
        foreach (range(1, 6) as $n) {
            $this->odd = $n % 2 === 0;
            $status[90001] = 'ACTIVE';
            $this->enter();
            $ad->update(['look_at' => now()]);
            $ad = $this->later($ad, 1);
        }
        $this->assertCount(4, $this->sms->sent);
    }

    public function test_hurry_stays_when_the_seller_wrote_it_and_unlimited_is_none(): void
    {
        $said = fn (string $text, string $typed): ?string => Adverts::plan(['products' => [$this->saree->product_id], 'text' => $text], new Amounts($typed), $typed)['text'];
        $this->assertSame('Last chance, order today', $said('Last chance, order today', 'Ad for the saree, write "Last chance, order today"'));
        $this->assertNull($said('Last chance, order today', 'Ad for the saree'));
        $this->assertSame('Unlimited colours', $said('Unlimited colours', 'Ad for the saree'));
        $this->assertNull($said('Limited stock', 'Ad for the saree'));
    }

    public function test_deleted_there_is_not_on_and_a_lost_campaign_is_said(): void
    {
        $status = [90001 => 'DELETED', 90002 => 'PAUSED', 90004 => 'ARCHIVED'];
        $this->meta($status, fn (string $what): ?int => $this->odd && $what === 'make campaigns' ? 503 : null);
        $ad = $this->work($this->pressed());
        foreach (range(1, 6) as $n) {
            $ad = $this->later($ad, 15);
        }
        $this->assertSame(['failed', 'away', null], [$ad->state, $ad->why, $ad->campaign_no]);
        $this->get(self::HOME."/$ad->id")->assertInertia(fn (Page $page) => $page->where('ad.begun', true)->where('ad.seen_off', false));
        $this->odd = false;
        Carbon::setTestNow('2027-03-20 12:00:00');
        $ad = $this->work($this->pressed());
        $this->assertSame(['made', false, true], [$ad->state, $ad->was_on, $ad->seen_off]);
        $this->assertSame([], $this->sms->sent);
    }

    public function test_no_ad_leads_to_a_page_that_buyers_can_not_open(): void
    {
        $this->account();
        $ad = $this->draft();
        $no = function () use ($ad): void {
            $this->get(self::HOME."/$ad->id")->assertInertia(fn (Page $page) => $page->where('ad.shown', false));
            $this->post(self::HOME."/$ad->id", ['press' => true] + $this->typed())->assertSessionHasErrors(['press' => __('ad_making.shut')]);
            $this->enter();
        };
        foreach (['draft', 'paused'] as $status) {
            $this->shop->update(['status' => $status]);
            $no();
        }
        $this->shop->update(['status' => 'live']);
        ShopFront::query()->update(['sells' => false]);
        $no();
        ShopFront::query()->update(['sells' => true]);
        $this->post(self::HOME."/$ad->id", ['press' => true] + $this->typed())->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('asked', $this->now($ad)->state);
    }

    public function test_the_size_of_a_product_is_not_its_money(): void
    {
        $of = fn (string $said, int $taka, string $name = 'Mustard oil 500 ml') => (new Amounts($said))->isOfProduct($taka * 100, $name);
        $this->assertTrue($of('Make an ad for the oil 500 ml for 5 days', 500));
        $this->assertTrue($of('৫০০ মিলি তেলের বিজ্ঞাপন', 500));
        $this->assertTrue($of('Make an ad for lamp 500', 500, 'Lamp 500'));
        $this->assertFalse($of('Make an ad for the oil 500 ml, 500 taka a day', 500));
        $this->assertFalse($of('Make an ad for the oil 500 ml, 300 taka a day', 300));
        $this->assertFalse($of('Make an ad for the saree, 500 a day', 500, 'Red saree'));
    }

    public function test_a_key_that_is_refused_is_said_and_one_that_was_changed_meanwhile_is_not(): void
    {
        $this->real();
        $account = $this->account();
        Http::fake(function () use ($account) {
            $this->odd && DB::table('maker_accounts')->where('id', $account->id)->update(['updated_at' => now()->addMinute()]);

            return Http::response(['error' => ['code' => 190, 'message' => 'Error validating access token']], 401);
        });
        $ad = $this->work($this->pressed());
        $this->assertSame(['failed', 'keys', 'ok'], [$ad->state, $ad->why, MakerAccount::mine()?->state]);
        $this->odd = false;
        $ad = $this->work($this->pressed());
        $this->assertSame(['failed', 'keys', 'refused'], [$ad->state, $ad->why, MakerAccount::mine()?->state]);
        $again = $this->draft();
        $this->post(self::HOME."/$again->id", ['press' => true] + $this->typed())->assertSessionHasErrors('press');
    }

    public function test_after_an_hour_without_an_answer_it_is_given_up(): void
    {
        $this->real();
        $this->account();
        Http::fake(['*' => Http::response('', 503)]);
        $ad = $this->pressed();
        foreach (range(1, 12) as $n) {
            Carbon::setTestNow(now()->addMinutes(15));
            $ad = $this->work($ad);
        }
        $this->assertSame(['failed', 'away', null], [$ad->state, $ad->why, $ad->next_at]);
        $this->assertLessThan(8, $ad->tries);
    }

    public function test_a_closed_shop_another_account_or_a_lost_picture_stops_it(): void
    {
        $account = $this->account();
        $ad = $this->pressed();
        $account->update(['code' => '7654321']);
        $this->assertSame('keys', $this->work($ad)->why);
        $ad = $this->pressed();
        foreach (Storage::disk('photos')->allFiles() as $file) {
            Storage::disk('photos')->delete($file);
        }
        $this->assertSame('picture', $this->work($ad)->why);
        $ad = $this->pressed();
        $this->shop->update(['status' => 'closed']);
        $this->assertSame('stopped', $this->work($ad)->why);
    }

    public function test_a_picture_made_for_a_draft_comes_back_to_it_and_what_failed_can_be_tried_again(): void
    {
        $this->account();
        $ad = $this->draft();
        $picture = $this->picture()->id;
        $this->post(self::HOME, ['product' => $this->saree->product_id, 'picture' => $picture])->assertRedirect(self::HOME."/$ad->id");
        $this->assertSame($picture, $this->now($ad)->picture_id);
        $this->post(self::HOME, ['product' => $this->saree->product_id, 'picture' => 999999])->assertSessionHasErrors('picture');
        $failed = $this->work($this->pressed(['text' => 'practice refused']));
        $this->assertSame(['failed', 'refused'], [$failed->state, $failed->why]);
        $this->post(self::HOME."/$failed->id/again")->assertRedirect();
        $this->enter();
        $new = MadeAd::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame(['draft', 'practice refused', 30000, null], [$new->state, $new->text, $new->day_amount, $new->once_key]);
        $this->post(self::HOME."/$new->id/again")->assertNotFound();
    }

    public function test_wrong_numbers_and_unproved_words_do_not_leave(): void
    {
        $this->account();
        $ad = $this->draft();
        $send = fn (array $other) => $this->post(self::HOME."/$ad->id", $this->typed($other));
        foreach ([['day' => '199'], ['day' => '5001'], ['day' => '300.50'], ['day' => 'many']] as $wrong) {
            $send($wrong)->assertSessionHasErrors('day_amount');
        }
        $send(['days' => 0])->assertSessionHasErrors('days');
        $send(['days' => 31])->assertSessionHasErrors('days');
        $send(['age_from' => 17])->assertSessionHasErrors('age');
        $send(['age_from' => 50, 'age_to' => 40])->assertSessionHasErrors('age');
        $send(['place' => 'london'])->assertSessionHasErrors('place');
        $send(['picture' => 999999])->assertSessionHasErrors('picture');
        $send(['text' => str_repeat('a', 501)])->assertSessionHasErrors('text');
        $send(['text' => 'It cures diabetes', 'press' => true])->assertSessionHasErrors('text');
        $send(['text' => '', 'press' => true])->assertSessionHasErrors('text');
        $send(['picture' => null, 'press' => true])->assertSessionHasErrors('picture');
        $this->enter();
        $this->saree->product->update(['status' => 'draft']);
        $send(['press' => true])->assertSessionHasErrors('press');
        $this->post(self::HOME, ['product' => $this->saree->product_id])->assertSessionHasErrors('product');
        $this->assertSame('draft', $this->now($ad)->state);
        Queue::assertNotPushed(MakeAd::class);
    }

    public function test_it_is_sent_once_and_ten_a_day_are_enough(): void
    {
        $this->account();
        $ad = $this->pressed();
        $this->post(self::HOME."/$ad->id", ['press' => true] + $this->typed(['text' => 'Other words']))->assertSessionHasErrors('press');
        $this->delete(self::HOME."/$ad->id")->assertNotFound();
        $this->assertSame('A red saree for Eid', $this->now($ad)->text);
        foreach (['text' => 'x', 'day_amount' => 40000, 'frozen' => '{}', 'once_key' => '00000000-0000-4000-8000-000000000000'] as $column => $value) {
            $this->assertSame('23514', $this->code(fn () => DB::table('made_ads')->where('id', $ad->id)->update([$column => $value])), $column);
        }
        foreach (range(2, Making::A_DAY) as $n) {
            $this->pressed();
        }
        $last = $this->draft();
        $this->post(self::HOME."/$last->id", ['press' => true] + $this->typed())->assertSessionHasErrors('press');
        Carbon::setTestNow('2027-03-21 12:00:01');
        $this->post(self::HOME."/$last->id", ['press' => true] + $this->typed())->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_without_an_account_or_when_it_is_off_nothing_is_sent(): void
    {
        $ad = $this->draft();
        $this->post(self::HOME."/$ad->id", ['press' => true] + $this->typed())->assertSessionHasErrors('press');
        // What was typed is kept all the same.
        $this->assertSame('A red saree for Eid', $this->now($ad)->text);
        $this->delete(self::HOME."/$ad->id")->assertRedirect();
        config(['poshora.ads.make' => 'off']);
        $this->get(self::HOME)->assertNotFound();
        $this->post(self::HOME, ['product' => $this->saree->product_id])->assertNotFound();
        config(['poshora.ads.make' => 'practice']);
        $this->app->detectEnvironment(fn () => 'production');
        $this->assertFalse(Making::isOffered());
    }

    public function test_another_shop_can_not_be_reached(): void
    {
        $ad = $this->draft();
        $other = $this->person('+8801712000008', 'Karim');
        $theirs = $this->shop($other, 'nokshi');
        $this->actingAs($other)->get("/s/nokshi/made-ads/$ad->id")->assertNotFound();
        $this->post("/s/nokshi/made-ads/$ad->id", $this->typed(['picture' => null]))->assertNotFound();
        $this->delete("/s/nokshi/made-ads/$ad->id")->assertNotFound();
        $picture = $this->picture();
        app(Tenant::class)->run($theirs, function () use ($picture, $theirs): void {
            app(Tenant::class)->forget();
            app(Tenant::class)->enter($theirs);
            $this->assertNotSame('', $this->code(fn () => DB::table('made_ads')->insert(['shop_id' => $theirs->id, 'by_name' => 'x', 'product_id' => $this->saree->product_id, 'picture_id' => $picture->id])));
        });
    }

    public function test_the_clock_finds_what_waits_and_forgets_old_drafts(): void
    {
        $this->account();
        $ad = $this->pressed();
        DB::table('made_ads')->where('id', $ad->id)->update(['next_at' => DB::raw("now() - interval '1 minute'")]);
        $old = $this->draft();
        DB::table('made_ads')->where('id', $old->id)->update(['created_at' => DB::raw("now() - interval '31 days'")]);
        app(Tenant::class)->forget();
        $this->assertSame([$ad->id], array_column(DB::select('select * from ads_to_make(10)'), 'id'));
        DB::select('select forget_ad_drafts()');
        $this->enter();
        $this->assertSame([$ad->id], MadeAd::query()->pluck('id')->all());
    }

    private function say(string $said): Turn
    {
        $this->enter();
        $seen = Turn::withDraft()->id ?? 0;
        $this->post('/s/rongdhonu/look/say', ['seen' => $seen, 'said' => $said])->assertRedirect()->assertSessionHasNoErrors();
        $this->enter();
        $turn = Turn::query()->orderByDesc('id')->firstOrFail();
        $member = Member::query()->where('user_id', $turn->user_id)->firstOrFail();
        app(Tenant::class)->forget();
        $this->app->call([new WorkOnWish($this->shop->id, $turn->id, $member->id), 'handle']);
        $this->enter();

        return Turn::query()->findOrFail($turn->id);
    }

    public function test_an_ad_asked_for_in_the_chat_waits_as_a_draft(): void
    {
        $this->app->instance(Writer::class, new PracticeWriter);
        $turn = $this->say('Make an ad for the red saree, 300 taka a day for 5 days');
        $ad = MadeAd::query()->where('turn_id', $turn->id)->firstOrFail();
        $this->assertSame(['draft', $this->saree->product_id, 30000, 5], [$ad->state, $ad->product_id, $ad->day_amount, $ad->days]);
        Queue::assertNotPushed(MakeAd::class);
        $this->get('/s/rongdhonu/look')->assertInertia(fn (Page $page) => $page->where('chat.turns.0.ad.url', "/s/rongdhonu/made-ads/$ad->id")->where('chat.turns.0.ad.day', 30000)->etc());

        // Money that nobody typed is not taken over.
        $steps = fn (array $step): Turn => $this->say('practice steps '.json_encode([$step]));
        $this->assertNotSame([], $steps(['do' => 'ad', 'products' => [$this->saree->product_id], 'amount' => null])->answer);
        $count = MadeAd::query()->count();
        $this->say('Make an ad for the red saree, 90 taka a day');
        $this->say('Make an ad for something we do not have');
        $this->assertCount($count, MadeAd::query()->get());
        config(['poshora.ads.make' => 'off']);
        $this->say('Make an ad for the red saree');
        $this->assertCount($count, MadeAd::query()->get());
    }
}
