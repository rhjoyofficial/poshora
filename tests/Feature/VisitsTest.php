<?php

namespace Tests\Feature;

use App\Modules\Messages\OwnerSms;
use App\Support\Counter;
use App\Support\Visits;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** What one stranger, or one seller, can use up. */
final class VisitsTest extends TestCase
{
    private Repository $people;

    private Repository $strangers;

    private function visits(): Visits
    {
        $this->people = Cache::build(['driver' => 'array']);
        $this->strangers = Cache::build(['driver' => 'array']);

        return new Visits($this->people, 43200, $this->strangers);
    }

    public function test_a_stranger_is_remembered_for_two_hours_and_a_seller_for_a_month(): void
    {
        $visits = $this->visits();
        $visits->write('a', 'stranger');
        $this->assertSame('stranger', $visits->read('a'));
        $this->travel(121)->minutes();
        $this->assertSame('', $visits->read('a'));

        Auth::guard('web')->setUser($this->person());
        $visits->write('b', 'seller');
        $this->travel(29)->days();
        $this->assertSame('seller', $visits->read('b'));
    }

    public function test_one_network_begins_only_so_many_visits(): void
    {
        $visits = $this->visits();
        $visits->write('mine', 'x');
        for ($i = 1; $i < Visits::NEW_A_MINUTE; $i++) {
            Counter::hit('visits:127.0.0.1', 60);
        }
        $this->assertTrue($visits->write('more', 'x'));
        $this->assertSame('', $visits->read('more'));
        // Whoever was there goes on.
        $visits->write('mine', 'y');
        $this->assertSame('y', $visits->read('mine'));
        $this->travel(61)->seconds();
        $visits->write('more', 'x');
        $this->assertSame('x', $visits->read('more'));
    }

    public function test_a_visit_has_only_so_much_room(): void
    {
        $visits = $this->visits();
        $visits->write('a', 'x');
        $visits->write('a', str_repeat('a', Visits::STRANGER_ROOM + 1));
        $this->assertSame('x', $visits->read('a'));

        Auth::guard('web')->setUser($this->person());
        $visits->write('b', str_repeat('a', Visits::STRANGER_ROOM + 1));
        $this->assertNotSame('', $visits->read('b'));
        // A browser that never brings its visit back.
        for ($i = 1; $i <= Visits::OWN_AN_HOUR; $i++) {
            $visits->write("c$i", 'x');
        }
        $this->assertSame(['x', ''], [$visits->read('c'.(Visits::OWN_AN_HOUR - 1)), $visits->read('c'.Visits::OWN_AN_HOUR)]);
        $visits->write('b', 'still here');
        $this->assertSame('still here', $visits->read('b'));
    }

    public function test_visits_of_strangers_never_stand_beside_those_of_people(): void
    {
        $visits = $this->visits();
        $visits->write('a', 'typing a phone number');
        $this->assertSame([null, 'typing a phone number'], [$this->people->get('a'), $this->strangers->get('stranger:a')]);
        // Signed in, and out again.
        Auth::guard('web')->setUser($this->person());
        $visits->write('a', 'seller');
        $this->assertSame('seller', $visits->read('a'));
        Auth::guard('web')->forgetUser();
        $visits->write('a', 'nobody');
        $this->assertSame([null, 'nobody'], [$this->people->get('a'), $visits->read('a')]);
        $visits->destroy('a');
        $this->assertSame('', $visits->read('a'));
    }

    public function test_a_page_that_ended_early_does_not_make_a_stranger_of_a_seller(): void
    {
        $session = app('session')->driver();
        $session->put(Auth::guard('web')->getName(), 7);
        request()->setLaravelSession($session);
        $this->visits()->write('a', 'seller');
        $this->assertSame('seller', $this->people->get('a'));
    }

    public function test_one_person_begins_only_so_many_visits_a_day(): void
    {
        $visits = $this->visits();
        Auth::guard('web')->setUser($this->person());
        for ($i = 1; $i <= Visits::OWN_A_DAY; $i++) {
            $i % Visits::OWN_AN_HOUR !== 0 || $this->travel(61)->minutes();
            $visits->write("c$i", 'x');
        }
        $visits->write('more', 'x');
        $this->assertSame(['x', ''], [$visits->read('c'.Visits::OWN_A_DAY), $visits->read('more')]);
    }

    public function test_what_was_typed_is_not_kept_in_the_visit(): void
    {
        $this->post('/language', ['locale' => 'xx', 'more' => str_repeat('a', 5000)])->assertRedirect()->assertSessionHasErrors('locale')->assertSessionMissing('_old_input');
    }

    public function test_an_endless_address_is_not_read(): void
    {
        $this->get('/sign-in?a='.str_repeat('a', 4100))->assertStatus(414);
        $this->get('/sign-in?a='.str_repeat('a', 2000))->assertOk();
    }

    public function test_sms_to_an_owner_end_each_day_and_warnings_have_their_own_places(): void
    {
        $owner = $this->person();
        $shop = $this->shop($owner);
        $more = $this->shop($owner, 'keya');
        $send = fn (int $i, bool $warning) => app(OwnerSms::class)->send($i % 2 === 0 ? $shop : $more, 'pay_phone', ['shop' => $shop->slug], $warning);
        for ($i = 0; $i < OwnerSms::A_DAY + 5; $i++) {
            $send($i, false);
        }
        $this->assertCount(OwnerSms::A_DAY, $this->sms->sent);
        for ($i = 0; $i < OwnerSms::WARNINGS_A_DAY + 5; $i++) {
            $send($i, true);
        }
        $this->assertCount(OwnerSms::A_DAY + OwnerSms::WARNINGS_A_DAY, $this->sms->sent);
        $last = end($this->sms->sent) ?: ['text' => ''];
        $this->assertSame(trans('sms.many_warnings', ['shop' => 'keya'], $owner->locale), $last['text']);
        // Another kind of warning still comes through.
        app(OwnerSms::class)->send($shop, 'data_asked', ['shop' => $shop->slug], warning: true);
        $this->assertStringContainsString($shop->slug, (end($this->sms->sent) ?: ['text' => ''])['text']);
        // What strangers set off takes no place of ours, and ours none of theirs.
        app(OwnerSms::class)->send($shop, 'booking_many', ['shop' => $shop->slug], byStranger: true);
        $this->assertCount(OwnerSms::A_DAY + OwnerSms::WARNINGS_A_DAY + 2, $this->sms->sent);
        $this->travel(1)->days();
        $send(0, false);
        $this->assertCount(OwnerSms::A_DAY + OwnerSms::WARNINGS_A_DAY + 3, $this->sms->sent);
    }
}
