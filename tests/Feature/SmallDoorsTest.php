<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Messages\Contracts\SmsSender;
use App\Modules\Messages\Enums\News;
use App\Modules\Messages\Wording;
use App\Modules\Orders\Models\Customer;
use App\Modules\Shopfront\Models\LandingPage;
use App\Modules\Shops\Actions\InviteStaff;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Watching\Fault;
use App\Modules\Watching\Look;
use App\Support\DatabaseFault;
use App\Support\Words;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Page;
use RuntimeException;
use Tests\PlanCase;
use Throwable;

/** Small things that a security check would ask about. */
class SmallDoorsTest extends PlanCase
{
    public function test_a_text_of_signs_that_nobody_sees_is_empty(): void
    {
        foreach (["\u{200D}\u{200C}", "\u{3164}\u{3164}", "\u{2800}", "\u{115F}\u{1160}", "\u{00AD}\u{FE0F}", "\u{00A0} ", "\u{0301}", "\u{E0041}"] as $nobody) {
            $this->assertSame('', Words::clean($nobody), bin2hex($nobody));
        }
        foreach (['ক্ষ', "র\u{200D}্যাব", '1', '?', '😀', 'Ä', '।'] as $seen) {
            $this->assertNotSame('', Words::clean($seen), $seen);
        }
    }

    public function test_what_the_browser_keeps_is_encrypted_and_goes_with_the_sign_out(): void
    {
        $this->actingAs($this->owner)->get('/s/rongdhonu/orders', ['X-Inertia' => 'true', 'X-Inertia-Version' => $this->version()])->assertOk()->assertJsonPath('encryptHistory', true)->assertJsonMissingPath('clearHistory');
        $this->post('/sign-out')->assertRedirect('/sign-in');
        $this->get('/sign-in', ['X-Inertia' => 'true', 'X-Inertia-Version' => $this->version()])->assertOk()->assertJsonPath('clearHistory', true);
    }

    private function version(): string
    {
        return (string) app(HandleInertiaRequests::class)->version(request());
    }

    public function test_the_log_and_the_list_of_broken_jobs_hold_no_values(): void
    {
        $said = '';
        Log::listen(function ($one) use (&$said): void {
            $said .= $one->message.json_encode($one->context);
        });
        Http::fake(['*' => Http::response('Sent to 01819336200 for Labonee', 500)]);
        $faults = [];
        foreach ([
            fn () => DB::transaction(fn () => DB::insert('insert into shop_members (shop_id, phone, role) values (?, ?, ?)', [$this->shop->id, '+8801819336200', 'Labonee'])),
            fn () => Http::get('https://sms.example/send?key=very-secret&to=01819336200')->throw(),
            fn () => throw new ConnectionException('cURL error 28 for https://sms.example/send?key=very-secret&to=01819336200'),
        ] as $work) {
            try {
                $work();
                $this->fail('It should have broken.');
            } catch (Throwable $e) {
                $faults[] = $e;
                report($e);
                report(new RuntimeException('Around it', previous: $e));
                app('queue.failer')->log('redis', 'messages', '{"uuid":"'.fake()->uuid().'"}', $e);
            }
        }
        $kept = implode("\n", DB::table('failed_jobs')->pluck('exception')->all());
        foreach (['Labonee', '01819336200', '1819336200', 'very-secret'] as $word) {
            $this->assertStringNotContainsString($word, $said);
            $this->assertStringNotContainsString($word, $kept);
        }
        $this->assertStringContainsString('23514', $said.$kept);
        $this->assertStringContainsString('"status":500', $said);
        $this->assertStringContainsString(ConnectionException::class, $kept);
        $this->assertSame(3, DB::table('failed_jobs')->count());
        // Our own words stay, or nobody could find the fault.
        $this->assertStringContainsString('SMS sender', DatabaseFault::told($this->ours()));
    }

    private function ours(): Throwable
    {
        config(['poshora.sms' => 'none']);
        try {
            $this->app->forgetInstance(SmsSender::class);

            return tap(new RuntimeException('none'), fn () => app(SmsSender::class));
        } catch (Throwable $e) {
            return $e;
        }
    }

    public function test_who_does_not_know_the_shop_reports_it_and_three_stop_it(): void
    {
        $seats = [];
        foreach (['+8801711000011', '+8801711000012', '+8801711000013'] as $i => $phone) {
            $this->enter();
            $this->assertSame([], $this->faults(), "after $i");
            $seat = app(InviteStaff::class)("Person $i", $phone, Role::Packer);
            $person = $this->person($phone, "Person $i");
            // Nobody else can answer for this person.
            $this->actingAs($this->owner)->post("/invites/$seat->id", ['yes' => false, 'report' => true]);
            $this->enter();
            $this->assertSame('invited', $seat->refresh()->status);
            $this->actingAs($person)->post("/invites/$seat->id", ['yes' => false, 'report' => true])->assertRedirect('/shops');
            $this->enter();
            $this->assertSame(['removed', 2], [$seat->refresh()->status, $seat->times_declined]);
            $seats[] = $seat->id;
        }
        $this->assertSame(['reports'], $this->faults());
        $this->assertSame(3, DB::table('audit_entries')->where('action', 'staff.declined')->whereIn('subject_id', $seats)->count());
        $this->assertSame(__('staff.reported'), $this->no('+8801711000014'));
        $this->travel(91)->days();
        $this->enter();
        $this->assertSame(1, Member::query()->whereNotNull('reported_at')->where('id', $seats[0])->count());
    }

    /** @return list<string> */
    private function faults(): array
    {
        return array_values(array_filter(array_map(fn (Fault $one) => $one->name, app(Look::class)->all()), fn (string $name) => $name === 'reports'));
    }

    private function no(string $phone): ?string
    {
        try {
            app(InviteStaff::class)('Somebody', $phone, Role::Packer);

            return null;
        } catch (ValidationException $e) {
            return $e->validator->errors()->first('phone');
        }
    }

    public function test_a_phone_that_is_looked_for_stands_in_no_address(): void
    {
        $this->enter();
        foreach (range(1, 45) as $i) {
            Customer::query()->forceCreate(['name' => "Buyer $i", 'phone' => sprintf('+88018193362%02d', $i)]);
        }
        $asked = ['X-Inertia' => 'true', 'X-Inertia-Version' => $this->version(), 'X-Words' => rawurlencode('018193362')];
        $to = urldecode((string) $this->actingAs($this->owner)->get('/s/rongdhonu/customers?q=old', $asked)->assertRedirect()->headers->get('Location'));
        $this->assertStringContainsString('q=~', $to);
        $this->assertStringNotContainsString('018193362', $to);

        // The browser sends the header again with the second question. That must not go round for ever.
        $page = $this->get($to, $asked)->assertOk()->assertJsonPath('props.search', '018193362');
        $after = (string) $page->json('props.after');
        $this->assertStringContainsString('q=~', urldecode($after));
        foreach ([$page->json('url'), $after] as $address) {
            $this->assertStringNotContainsString('8193362', urldecode((string) $address));
        }
        // Without the header: reload, and the next page.
        unset($asked['X-Words']);
        $this->get($to, $asked)->assertOk()->assertJsonPath('props.search', '018193362');
        $this->assertNotEmpty($this->get($after, $asked)->assertOk()->assertJsonPath('props.search', '018193362')->json('props.rows'));

        // Something else that we sealed, or nothing of ours, is no search and no error.
        foreach (['~abc', '~', '~'.rtrim(strtr(Crypt::encryptString('secret'), '+/', '-_'), '=')] as $wrong) {
            $this->get('/s/rongdhonu/customers?q='.$wrong, $asked)->assertOk()->assertJsonPath('props.search', '');
        }
        // The address was passed on: to a colleague, and to the same person in another shop.
        $colleague = $this->person('+8801712000044');
        $this->seat($this->shop, $colleague, Role::Manager);
        $this->actingAs($colleague)->get($to, $asked)->assertOk()->assertJsonPath('props.search', '');
        $other = $this->shop($this->owner, 'other-shop');
        $this->actingAs($this->owner)->get(str_replace('rongdhonu', $other->slug, $to), $asked)->assertOk()->assertJsonPath('props.search', '');
        $this->get($to, $asked)->assertOk()->assertJsonPath('props.search', '018193362');

        $this->get('/s/rongdhonu/customers?q=Buyer', $asked)->assertOk()->assertJsonPath('props.search', 'Buyer')->assertJsonPath('url', '/s/rongdhonu/customers?q=Buyer');
        // The quick search has no address to keep.
        $this->getJson('/s/rongdhonu/find', ['X-Words' => rawurlencode('নাই এমন 01819336201')])->assertOk();
    }

    public function test_a_shop_invites_thirty_people_a_day_at_most(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->assertNull($this->no(sprintf('+88017110001%02d', $i)));
        }
        $this->assertSame(__('staff.too_many'), $this->no('+8801711000200'));
        $this->travel(25)->hours();
        $this->assertNull($this->no('+8801711000200'));
    }

    public function test_help_takes_thirty_photos_a_day_and_words_still(): void
    {
        Storage::fake('private_photos');
        for ($i = 0; $i < 30; $i++) {
            $i % 20 === 0 && $this->travel(2)->minutes();
            $this->actingAs($this->owner)->post('/s/rongdhonu/help', ['photo' => UploadedFile::fake()->image('a.jpg', 40, 40)])->assertSessionHasNoErrors();
        }
        $this->travel(2)->minutes();
        $this->post('/s/rongdhonu/help', ['photo' => UploadedFile::fake()->image('a.jpg', 40, 40)])->assertSessionHasErrors(['photo' => __('help.many_photos')]);
        $this->post('/s/rongdhonu/help', ['body' => 'And how do I print?'])->assertSessionHasNoErrors();
    }

    public function test_promises_of_a_cure_are_refused_in_an_sms_and_shown_on_an_offer_page(): void
    {
        $this->assertSame('claim', Wording::wrong(News::Sent, 'এই তেল ডায়াবেটিস সারায়। {link}'));
        foreach (News::cases() as $news) {
            $this->assertNull(Wording::wrong($news, Wording::usual($news)), $news->value);
        }
        $page = LandingPage::query()->create(['product_id' => Product::query()->firstOrFail()->id, 'slug' => 'oil', 'headline' => 'This oil cures diabetes', 'body' => 'Soft cotton', 'live' => true]);
        $this->actingAs($this->owner)->get("/s/rongdhonu/offers/page/$page->id")->assertInertia(fn (Page $one) => $one->component('shopfront/landing')->has('claims', 1));
        $this->get('/s/rongdhonu/offers/page/new')->assertInertia(fn (Page $one) => $one->where('claims', []));
    }
}
