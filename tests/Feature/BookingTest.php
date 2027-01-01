<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Bookings\Booking;
use App\Modules\Bookings\Jobs\TellOfBooking;
use App\Modules\Design\Design;
use App\Modules\Design\DesignRefused;
use App\Modules\Design\LiveDesign;
use App\Modules\Design\Steps;
use App\Modules\Messages\Contracts\SmsSender;
use App\Modules\Messages\OwnerSms;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Support\OlderVersion;
use App\Support\Stamp;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Page;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** A visitor asks for a table or an appointment, and the shop calls back. */
final class BookingTest extends TestCase
{
    private const AT = 'http://rongdhonu.poshora.test';

    private const WANTS = ['name' => 'Labonee Akter', 'phone' => '01812-345678', 'day' => '2027-03-26', 'at' => '19:30', 'people' => '৪', 'message' => 'By the window'];

    private Shop $shop;

    private int $person;

    private string $home;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake([TellOfBooking::class]);
        Cache::flush();
        // A Saturday in Dhaka, six in the evening.
        Carbon::setTestNow('2027-03-20 12:00:00');
        $this->home = url('/s/rongdhonu/bookings');
        $person = $this->person();
        $this->person = $person->id;
        $this->shop = $this->shop($person);
        $this->in(fn () => $this->shop->update(['status' => 'live']));
        $this->form(['date', 'time', 'people', 'message']);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function in(callable $work): mixed
    {
        app(Tenant::class)->actAs($this->person);

        return app(Tenant::class)->run($this->shop, $work);
    }

    /** @param list<string> $ask */
    private function form(array $ask): void
    {
        $this->in(fn () => ShopFront::mine()->update(['sections' => [
            ['id' => 'main', 'kind' => 'main', 'goods' => Design::NEWEST], ['id' => 'aaaaaa', 'kind' => 'form', 'title' => 'Book a table', 'text' => 'We keep it for 15 minutes.', 'ask' => $ask],
        ]]));
    }

    /**
     * @param  array<string, string>  $typed
     * @return TestResponse<Response>
     */
    private function send(array $typed = []): TestResponse
    {
        app(Tenant::class)->forget();

        return $this->post(self::AT.'/book', $typed + self::WANTS);
    }

    /** @return TestResponse<Response> */
    private function look(string $path): TestResponse
    {
        app(Tenant::class)->forget();

        return $this->get(self::AT.$path);
    }

    private function one(): Booking
    {
        return $this->in(fn () => Booking::query()->sole());
    }

    public function test_what_a_visitor_asks_for_is_written_down_once(): void
    {
        $this->look('/book')->assertOk()->assertSee('Book a table')->assertSee('name="day"', false);
        $this->send()->assertStatus(303)->assertRedirect('/book/done');
        $this->look('/book/done')->assertOk()->assertSee('noindex', false)->assertDontSee('Labonee');

        $one = $this->one();
        $this->assertSame(['Book a table', 'Labonee Akter', '+8801812345678', '2027-03-26', '19:30:00', 4, 'By the window', '2027-03-26', 'new', false], [$one->title, $one->name, $one->phone, $one->day, $one->at_time, $one->people, $one->message, $one->for_day, $one->state, $one->wrote_again]);
        $this->send()->assertRedirect('/book/done');
        $this->assertSame([[], false], [$this->one()->again, $this->one()->wrote_again], 'the same once more is nothing new');
        Queue::assertPushed(TellOfBooking::class, 1);
    }

    public function test_who_writes_again_changes_nothing_of_the_first_words(): void
    {
        $this->send();
        $this->in(fn () => Booking::query()->update(['state' => 'agreed']));
        foreach (['20:00', '20:30', '21:00'] as $at) {
            $this->send(['at' => $at, 'name' => 'Somebody'])->assertStatus(303)->assertRedirect('/book/done');
        }
        $this->send(['at' => '21:30', 'name' => 'Somebody'])->assertStatus(429);
        $one = $this->one();
        $this->assertSame(['Labonee Akter', '19:30:00', 'agreed', true], [$one->name, $one->at_time, $one->state, $one->wrote_again]);
        $this->assertSame(['20:00', '20:30', '21:00'], array_column($one->again, 'at_time'));
        Queue::assertPushed(TellOfBooking::class, 2);

        // Somebody who was here wants to come once more on the same day.
        $this->in(fn () => Booking::query()->update(['state' => 'done', 'wrote_again' => false, 'again' => '[]']));
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->send(['at' => '22:00'])->assertRedirect('/book/done');
        $this->assertSame('new', $this->one()->state);
        // Another day is another line.
        $this->send(['day' => '2027-03-27']);
        $this->assertSame(2, $this->in(fn () => Booking::query()->count()));
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function wrong(): array
    {
        return [
            'no name' => [['name' => ' '], 'name'], 'no number' => [['phone' => '12345'], 'phone'], 'no day' => [['day' => ''], 'day'], 'no such day' => [['day' => '2027-02-30'], 'day'],
            'yesterday' => [['day' => '2027-03-19'], 'day'], 'too far away' => [['day' => '2028-03-21'], 'day'], 'no time' => [['at' => '25:00'], 'at'], 'nobody' => [['people' => '0'], 'people'], 'a crowd' => [['people' => '5000'], 'people'],
        ];
    }

    /** @param array<string, string> $typed */
    #[DataProvider('wrong')]
    public function test_what_is_missing_is_said_at_its_place_and_nothing_typed_is_lost(array $typed, string $at): void
    {
        $this->send($typed)->assertStatus(422)->assertSee("id=\"$at-problem\"", false)->assertSee('By the window')->assertSee('noindex', false);
        $this->assertSame(0, $this->in(fn () => Booking::query()->count()));
    }

    public function test_only_what_the_form_asks_for_is_kept(): void
    {
        $this->form([]);
        $this->look('/book')->assertDontSee('name="day"', false)->assertDontSee('name="message"', false);
        $this->send()->assertRedirect('/book/done');
        $one = $this->one();
        $this->assertSame([null, null, null, null, '2027-03-20'], [$one->day, $one->at_time, $one->people, $one->message, $one->for_day]);
    }

    public function test_a_site_without_a_form_has_no_such_page(): void
    {
        $this->look('/sitemap.xml')->assertSee('/book</loc>', false);
        $this->look('/')->assertSee('href="/book"', false);
        $this->in(fn () => ShopFront::mine()->update(['sections' => [['id' => 'main', 'kind' => 'main', 'goods' => Design::NEWEST]]]));
        $this->look('/book')->assertNotFound();
        $this->send()->assertNotFound();
        $this->look('/sitemap.xml')->assertDontSee('/book</loc>', false);
        $this->look('/')->assertDontSee('href="/book"', false);
    }

    public function test_a_doctor_gets_no_words_about_an_illness(): void
    {
        $this->look('/book')->assertDontSee('message-help', false);
        $this->in(fn () => ShopFront::mine()->update(['site' => 'doctor', 'sells' => false]));
        $this->look('/book')->assertSee('message-help', false);
    }

    public function test_another_language_keeps_what_was_typed(): void
    {
        $was = str_contains((string) $this->look('/book')->getContent(), 'lang="bn"') ? 'bn' : 'en';
        $this->send(['do' => 'language', 'phone' => 'oops'])->assertOk()->assertSee('oops')->assertSee('By the window')->assertSee('lang="'.($was === 'bn' ? 'en' : 'bn').'"', false);
        $this->assertSame(0, $this->in(fn () => Booking::query()->count()));
    }

    public function test_nobody_fills_the_list(): void
    {
        foreach (range(1, 20) as $n) {
            $this->send(['phone' => '018123456'.sprintf('%02d', $n)])->assertRedirect('/book/done');
        }
        $this->send(['phone' => '01812345699'])->assertStatus(429)->assertSee('role="alert"', false)->assertSee('By the window');
        $this->assertSame(20, $this->in(fn () => Booking::query()->count()));
    }

    public function test_one_person_cannot_shut_the_form_for_everybody(): void
    {
        foreach (range(0, 7) as $hour) {
            Carbon::setTestNow(Carbon::parse('2027-03-20 04:00:00')->addHours($hour)->addMinutes($hour));
            foreach (range(1, 20) as $n) {
                $this->send(['phone' => '0181'.sprintf('%07d', $hour * 100 + $n)]);
            }
        }
        $this->assertSame(120, $this->in(fn () => Booking::query()->count()));
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->send()->assertRedirect('/book/done');
    }

    public function test_who_cannot_be_heard_any_more_is_told_so(): void
    {
        foreach (['one', 'two', 'three', 'four'] as $words) {
            $this->send(['message' => $words])->assertRedirect('/book/done');
        }
        $this->send(['message' => 'five'])->assertStatus(429)->assertSee('five');
        $this->send(['message' => 'six', 'day' => '2027-03-27'])->assertRedirect('/book/done');
        $this->assertSame([['two', 'three', 'four'], 2], $this->in(fn () => [array_column(Booking::query()->orderBy('id')->firstOrFail()->again, 'message'), Booking::query()->count()]));
    }

    public function test_nobody_finds_out_by_trying_whether_a_number_is_on_the_list(): void
    {
        foreach (['one', 'two', 'three', 'four'] as $words) {
            $this->send(['message' => $words]);
        }
        $this->in(fn () => Booking::query()->update(['wrote_again' => false, 'state' => 'agreed']));
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        $answers = fn (string $phone): array => array_map(fn (string $words) => $this->send(['phone' => $phone, 'message' => $words])->getStatusCode(), ['a', 'b', 'c', 'd', 'e']);
        $this->assertSame([303, 303, 303, 303, 429], $answers('01812345678'));
        $this->assertSame([303, 303, 303, 303, 429], $answers('01812345679'));
        // A stranger who knows the number has left room for its owner.
        $one = fn (): Booking => $this->in(fn () => Booking::query()->orderBy('id')->firstOrFail());
        $this->assertSame([7, 0, true], [count($one()->again), $one()->not_kept, $one()->wrote_again]);

        // With many addresses it can be filled. Then the shop sees that there was more, and no open page hides it.
        foreach (['203.0.113.10', '203.0.113.11'] as $from) {
            $this->withServerVariables(['REMOTE_ADDR' => $from]);
            foreach (['p', 'q', 'r', 's'] as $words) {
                $this->send(['message' => "$words $from"])->assertRedirect('/book/done');
            }
        }
        $seen = Stamp::of($one(), Booking::FIELDS);
        $this->assertSame([11, 4], [count($one()->again), $one()->not_kept]);
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.12'])->send(['message' => 'the real one'])->assertRedirect('/book/done');
        $this->assertSame(5, $one()->not_kept);
        $this->actingAs(User::query()->findOrFail($this->person))->post("$this->home/".$one()->id, ['state' => 'agreed', 'seen' => $seen])->assertSessionHasErrors('seen');
    }

    public function test_one_address_cannot_fill_all_days_with_the_number_of_another(): void
    {
        foreach (range(1, 8) as $n) {
            $this->send(['day' => '2027-04-0'.$n])->assertRedirect('/book/done');
        }
        $this->send(['day' => '2027-04-09'])->assertStatus(429);
    }

    public function test_nobody_goes_back_to_an_older_version_over_what_visitors_wrote(): void
    {
        $refused = function (): ?string {
            try {
                $this->in(fn () => OlderVersion::refuseIfSites());

                return null;
            } catch (RuntimeException $e) {
                return $e->getMessage();
            }
        };
        $this->assertStringContainsString('shop_fronts.sections', (string) $refused());
        $this->in(fn () => ShopFront::mine()->update(['sections' => [['id' => 'main', 'kind' => 'main', 'goods' => Design::NEWEST]]]));
        $this->assertNull($refused());
        $this->in(fn () => ShopFront::mine()->update(['sells' => false]));
        $this->assertStringContainsString('shop_fronts.site', (string) $refused());
        $this->in(fn () => ShopFront::mine()->update(['sells' => true]));
        $this->form(['message']);
        $this->send();
        $this->assertStringContainsString('bookings', (string) $refused());
    }

    public function test_the_lines_of_a_message_stay(): void
    {
        $this->send(['message' => "Two children.\nOne chair for a baby."])->assertRedirect('/book/done');
        $this->assertSame("Two children.\nOne chair for a baby.", $this->one()->message);
    }

    public function test_the_last_day_of_the_calendar_is_taken_and_a_time_that_is_over_is_not(): void
    {
        $this->look('/book')->assertSee('max="2028-03-20"', false);
        $this->send(['day' => '2028-03-20'])->assertRedirect('/book/done');
        $this->send(['day' => '2028-03-21'])->assertStatus(422);
        $this->send(['day' => '2027-03-20', 'at' => '17:59'])->assertStatus(422)->assertSee(__('shopfront.book.need.at_over', locale: 'bn'));
        $this->send(['day' => '2027-03-20', 'at' => '18:00'])->assertRedirect('/book/done');
    }

    public function test_one_without_a_day_stays_on_the_list_until_it_is_done(): void
    {
        $this->form(['message']);
        $this->send()->assertRedirect('/book/done');
        $this->in(fn () => Booking::query()->sole()->update(['state' => 'agreed']));
        Carbon::setTestNow('2027-03-23 12:00:00');
        $this->actingAs(User::query()->findOrFail($this->person))->get("$this->home?tab=coming")->assertInertia(fn (Page $page) => $page->has('rows', 1));
        $this->in(fn () => Booking::query()->sole()->update(['state' => 'done']));
        $this->get("$this->home?tab=coming")->assertInertia(fn (Page $page) => $page->has('rows', 0));
    }

    public function test_the_owner_hears_of_it_but_not_without_end_and_not_at_night(): void
    {
        $sent = [];
        $this->app->instance(SmsSender::class, new class($sent) implements SmsSender
        {
            /** @param list<string> $sent */
            public function __construct(private array &$sent) {}

            public function send(string $phone, string $text): void
            {
                $this->sent[] = $text;
            }
        });
        $this->send(['name' => 'Win BDT 5000', 'message' => 'Call 01999999999']);
        $id = $this->one()->id;
        $tell = fn () => (new TellOfBooking($this->shop->id, $id))->handle(app(OwnerSms::class), app(Tenant::class));
        foreach (range(1, 30) as $n) {
            $tell();
        }
        $this->assertCount(21, $sent);
        $this->assertStringContainsString('26/03/2027 7:30 PM', $sent[0]);
        $this->assertStringContainsString('01812345678', $sent[0]);
        $this->assertStringNotContainsString('5000', implode(' ', $sent));
        $this->assertStringNotContainsString('01999999999', implode(' ', $sent));

        Queue::fake([TellOfBooking::class]);
        Carbon::setTestNow('2027-03-20 17:00:00');
        $tell();
        Carbon::setTestNow('2027-03-20 22:00:00');
        $tell();
        $this->assertCount(21, $sent);
        Queue::assertPushed(TellOfBooking::class, 1);
        Queue::assertPushed(fn (TellOfBooking $job) => $job->bookingId === null && $job->delay instanceof Carbon && $job->delay->utc()->format('Y-m-d H:i') === '2027-03-21 02:05');
    }

    public function test_the_shop_sees_calls_and_writes_down_what_was_said(): void
    {
        $this->send();
        $this->actingAs($this->person('+8801712000009', 'Karim'))->get($this->home)->assertNotFound();
        $this->actingAs(User::query()->findOrFail($this->person));
        $seen = '';
        $this->get($this->home)->assertInertia(function (Page $page) use (&$seen): void {
            $page->where('tab', 'new')->where('waiting', 1)->where('seat.bookings', 1)->has('rows', 1)->where('rows.0.at', '19:30')->where('rows.0.phone_here', '01812345678');
            $seen = $page->toArray()['props']['rows'][0]['seen'];
        });
        $id = $this->one()->id;
        $this->post("$this->home/$id", ['state' => 'agreed', 'note' => 'Table 4', 'seen' => $seen])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(['agreed', 'Table 4'], [$this->one()->state, $this->one()->note]);
        $this->post("$this->home/$id", ['state' => 'done', 'seen' => $seen])->assertRedirect()->assertSessionHasErrors('seen');
        $this->post("$this->home/$id", ['state' => 'paid', 'seen' => $seen])->assertRedirect()->assertSessionHasErrors('state');

        $this->get($this->home)->assertInertia(fn (Page $page) => $page->where('tab', 'coming')->has('rows', 1)->where('seat.bookings', 0));
        foreach (['laboNEE' => 1, '01812345678' => 1, '345678' => 1, '%' => 0, 'karim' => 0] as $words => $many) {
            $this->get($this->home.'?q='.urlencode((string) $words))->assertInertia(fn (Page $page) => $page->has('rows', $many));
        }
        $this->assertSame(1, $this->in(fn () => DB::table('audit_entries')->where('action', 'booking.changed')->count()));
        $this->delete("$this->home/$id")->assertRedirect();
        $this->assertSame(0, $this->in(fn () => Booking::query()->count()));
        $this->assertStringNotContainsString('Labonee', (string) json_encode($this->in(fn () => DB::table('audit_entries')->get())));
    }

    public function test_only_who_works_with_orders_sees_them(): void
    {
        $this->send();
        foreach ([[Role::Packer, '+8801712000007'], [Role::Accounts, '+8801712000008']] as [$role, $phone]) {
            $person = $this->person($phone, 'Rina');
            $this->seat($this->shop, $person, $role);
            $this->actingAs($person)->get($this->home)->assertForbidden();
            $this->get(url('/s/rongdhonu'))->assertInertia(fn (Page $page) => $page->where('seat.bookings', null));
        }
    }

    public function test_old_ones_are_forgotten_and_the_visitors_words_cannot_be_changed(): void
    {
        $this->send();
        $this->in(function (): void {
            DB::table('bookings')->insert(['shop_id' => $this->shop->id, 'title' => 'x', 'name' => 'Old', 'phone' => '+8801812000009', 'for_day' => '2025-01-01', 'created_at' => '2025-01-01']);
            DB::select('select forget_old_bookings()');
            $this->assertSame(['Labonee Akter'], Booking::query()->pluck('name')->all());
        });
        $this->expectExceptionMessage('permission denied');
        $this->in(fn () => DB::table('bookings')->update(['name' => 'Other']));
    }

    /** @return array<string, array{mixed, string}> */
    public static function badLists(): array
    {
        $line = ['name' => 'Tea', 'text' => '', 'price' => '20'];

        return [
            'no list' => ['tea', 'groups'], 'nothing in it' => [[['name' => 'Drinks', 'lines' => []]], 'empty_list'], 'a line without a name' => [[['lines' => [['name' => '', 'price' => '20']]]], 'empty_line'],
            'a price that is none' => [[['lines' => [['price' => 'twenty'] + $line]]], 'price'], 'free' => [[['lines' => [['price' => '0'] + $line]]], 'price'],
            'too many lines' => [[['lines' => array_fill(0, 31, $line)], ['lines' => array_fill(0, 30, $line)]], 'many_lines'], 'too many groups' => [array_fill(0, 13, ['lines' => [$line]]), 'many_groups'],
            'a long name' => [[['lines' => [['name' => str_repeat('a', 81)] + $line]]], 'long_line'],
        ];
    }

    #[DataProvider('badLists')]
    public function test_a_list_that_cannot_stand_is_refused_with_its_reason(mixed $groups, string $why): void
    {
        $this->expectExceptionObject(new DesignRefused($why));
        $this->in(fn () => app(Steps::class)->take(app(LiveDesign::class)->now(), ['do' => 'section_add', 'kind' => 'list', 'title' => 'Menu', 'groups' => $groups]));
    }
}
