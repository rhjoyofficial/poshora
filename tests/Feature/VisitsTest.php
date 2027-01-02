<?php

namespace Tests\Feature;

use App\Modules\Messages\OwnerSms;
use App\Support\Counter;
use App\Support\Visits;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/** What one stranger, or one seller, can use up. */
final class VisitsTest extends TestCase
{
    public function test_a_stranger_is_remembered_for_two_hours_and_a_seller_for_a_month(): void
    {
        $visits = new Visits(Cache::store(), 43200);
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
        $visits = new Visits(Cache::store(), 43200);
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
        $this->travel(1)->days();
        $send(0, false);
        $this->assertCount(OwnerSms::A_DAY + OwnerSms::WARNINGS_A_DAY + 2, $this->sms->sent);
    }
}
