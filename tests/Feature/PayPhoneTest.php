<?php

namespace Tests\Feature;

use App\Modules\Orders\Actions\TakePayment;
use App\Modules\Orders\Actions\WriteOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\StaffOrder;
use App\Modules\Payments\Actions\ClaimPaid;
use App\Modules\Payments\Actions\DecideClaim;
use App\Modules\Payments\Actions\PhoneCode;
use App\Modules\Payments\Jobs\MatchText;
use App\Modules\Payments\Jobs\TellOfPhone;
use App\Modules\Payments\Models\PayClaim;
use App\Modules\Payments\Models\PayNumber;
use App\Modules\Payments\Models\PayPhone;
use App\Modules\Payments\Models\PayText;
use App\Modules\Shops\Enums\Role;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\PlanCase;

/** The door for the phone of a shop. Whoever holds its key can make an order paid, so everything here is tried from outside. */
final class PayPhoneTest extends PlanCase
{
    private const NAGAD = '01712000001';

    private string $key = '';

    protected function setUp(): void
    {
        parent::setUp();
        // The time of an order comes from the database, which knows no other clock than the true one.
        Carbon::setTestNow();
        config(['poshora.pay_phones.on' => true, 'poshora.pay_phones.most' => 5000]);
        PayNumber::query()->create(['how' => 'nagad', 'kind' => 'personal', 'number' => self::NAGAD]);
        $this->key = $this->joined();
    }

    private function fresh(): string
    {
        return app(PhoneCode::class)->make($this->shop, $this->owner->id);
    }

    private function joined(): string
    {
        $key = (string) $this->postJson('/hooks/pay-phone/join', ['code' => $this->fresh(), 'name' => 'Samsung A15'])->assertOk()->json('key');
        $this->enter();

        return $key;
    }

    /** @param array<string, mixed> $more
     * @return TestResponse<Response>
     */
    private function hears(array $more = [], ?string $key = null): TestResponse
    {
        return $this->sends(['texts' => [$more + ['how' => 'nagad', 'trx' => '71ABC234', 'came' => 57000, 'end' => '0001', 'at' => $this->clockNow()]]], $key);
    }

    /** @param array<string, mixed> $body
     * @return TestResponse<Response>
     */
    private function sends(array $body, ?string $key = null, string $to = ''): TestResponse
    {
        $answer = $this->postJson("/hooks/pay-phone$to", $body, ['Authorization' => 'Bearer '.($key ?? $this->key)]);
        $this->enter();

        return $answer;
    }

    private function clockNow(): int
    {
        return now()->getTimestamp();
    }

    private function claim(Order $order, int $amount = 57000, string $trx = '71ABC234', string $sender = '01812000001'): PayClaim
    {
        return app(ClaimPaid::class)($order->id, 'nagad', self::NAGAD, $amount, 0, $trx, $sender, (string) Str::uuid());
    }

    private function match(string $trx = '71ABC234'): void
    {
        app()->call([new MatchText($this->shop->id, 'nagad', $trx), 'handle']);
        $this->enter();
    }

    public function test_a_claim_and_a_message_meet_whichever_comes_first(): void
    {
        $order = $this->written();
        $claim = $this->claim($order);
        $this->hears()->assertOk()->assertExactJson(['status' => 'ok']);
        Queue::assertPushed(MatchText::class, fn (MatchText $job) => $job->shopId === $this->shop->id && $job->trx === '71ABC234');
        self::assertSame(0, $order->refresh()->paid, 'only the queue counts money');
        $this->match();
        self::assertSame([57000, 'yes', true, null], [$order->refresh()->paid, $claim->refresh()->state, $claim->by_itself, $claim->by_name]);
        self::assertSame(1, $order->events()->where('kind', 'claim_by_phone')->count());

        $this->hears(['trx' => 'FIRST1234'])->assertOk();
        $second = $this->written();
        $this->claim($second, trx: 'FIRST1234');
        Queue::assertPushed(MatchText::class, fn (MatchText $job) => $job->trx === 'FIRST1234');
        $this->match('FIRST1234');
        self::assertSame(57000, $second->refresh()->paid);
        // Once more changes nothing.
        $this->match('FIRST1234');
        self::assertSame(57000, $second->refresh()->paid);
    }

    public function test_what_does_not_agree_waits_for_a_person_who_sees_what_the_phone_said(): void
    {
        $cases = [
            'another sum' => ['SUM123456', ['came' => 56000], 57000],
            'another sender' => ['END123456', ['end' => '9999'], 57000],
            'no sender in the message' => ['NOEND1234', ['end' => null], 57000],
            'from before the order' => ['OLD123456', ['at' => 0], 57000],
        ];
        foreach ($cases as $why => [$trx, $said, $amount]) {
            $order = $this->written();
            $claim = $this->claim($order, $amount, $trx);
            if (isset($said['at'])) {
                $said['at'] = $order->created_at->getTimestamp() - 7200;
            }
            $this->hears(['trx' => $trx] + $said)->assertOk();
            $this->match($trx);
            self::assertSame(['waiting', 0], [$claim->refresh()->state, $order->refresh()->paid], $why);
            self::assertTrue(PayText::query()->where('trx', $trx)->exists(), $why);
        }
        $this->actingAs($this->owner)->get("/s/{$this->shop->slug}/orders/payments")->assertOk()
            ->assertInertia(fn ($page) => $page->has('claims', 4)->where('claims.0.phone', 56000)->where('claims.1.phone', 57000));
    }

    public function test_much_money_and_a_changed_order_are_looked_at(): void
    {
        config(['poshora.pay_phones.most' => 569]);
        $order = $this->written();
        $this->claim($order);
        $this->hears();
        $this->match();
        self::assertSame(0, $order->refresh()->paid);

        config(['poshora.pay_phones.most' => 570]);
        // One poisha less to pay than was sent: somebody has to give the rest back.
        app(WriteOrder::class)->change($order->id, $order->version, new StaffOrder(new Buyer('Labonee', '+8801819336200', 'House 14', 'dhaka'), Basket::of([$this->saree->id => 1]), 7000, 5000, 52000));
        $this->match();
        self::assertSame([0, 'waiting'], [$order->refresh()->paid, PayClaim::query()->value('state')]);
    }

    public function test_many_small_sums_are_not_a_way_around_the_limit(): void
    {
        config(['poshora.pay_phones.most' => 500, 'poshora.pay_phones.most_a_day' => 900]);
        $pay = function (Order $order, string $trx, int $amount): string {
            $claim = $this->claim($order, $amount, $trx);
            $this->hears(['trx' => $trx, 'came' => $amount]);
            $this->match($trx);

            return $claim->refresh()->state;
        };
        [$one, $two, $three, $four] = [$this->written(), $this->written(), $this->written(), $this->written()];
        self::assertSame(['yes', 'waiting'], [$pay($one, 'PART12345', 30000), $pay($one, 'PART22345', 20001)], 'one order');
        self::assertSame(['yes', 'waiting', 'yes'], [$pay($two, 'PART32345', 50000), $pay($three, 'PART42345', 10001), $pay($four, 'PART52345', 10000)], 'one shop in a day');
        self::assertSame([30000, 50000, 0, 10000], [$one->refresh()->paid, $two->refresh()->paid, $three->refresh()->paid, $four->refresh()->paid]);
    }

    public function test_nothing_that_a_removed_phone_said_counts_or_stands_in_the_way(): void
    {
        $claim = $this->claim($this->written());
        $this->hears(['came' => 57000]);
        app(PhoneCode::class)->off((int) PayPhone::query()->value('id'));
        $this->match();
        self::assertSame(['waiting', 0], [$claim->refresh()->state, PayText::query()->count()]);

        // The true phone, joined anew, is heard.
        $this->hears(key: $this->joined())->assertOk();
        $this->match();
        self::assertSame('yes', $claim->refresh()->state);
    }

    public function test_money_that_was_written_by_hand_does_not_count_again(): void
    {
        [$one, $two] = [$this->written(), $this->written()];
        $claim = $this->claim($two);
        app(TakePayment::class)($one->id, 57000, 'nagad', '71abc-234', (string) Str::uuid());
        $this->hears();
        $this->match();
        self::assertSame(['waiting', 0], [$claim->refresh()->state, $two->refresh()->paid]);
    }

    public function test_what_a_person_has_said_is_not_overruled_by_a_phone(): void
    {
        [$one, $two] = [$this->written(), $this->written()];
        app(DecideClaim::class)->no($this->claim($one)->id, 'not_come');
        $this->hears();
        foreach ([$one, $two] as $order) {
            $claim = $this->claim($order);
            $this->match();
            self::assertSame(['waiting', 0], [$claim->refresh()->state, $order->refresh()->paid]);
            app(DecideClaim::class)->no($claim->id, 'not_come');
        }
        // A person may change their mind.
        app(DecideClaim::class)->yes($this->claim($one)->id, 57000);
        self::assertSame(57000, $one->refresh()->paid);
    }

    public function test_signs_that_look_alike_meet_and_three_digits_are_too_few(): void
    {
        $meets = function (string $trx, string $said, string $sender, string $end, string $how = 'nagad'): string {
            $claim = app(ClaimPaid::class)($this->written()->id, $how, self::NAGAD, 57000, 0, $trx, $sender, (string) Str::uuid());
            $this->hears(['trx' => $said, 'end' => $end, 'how' => $how])->assertOk();
            app()->call([new MatchText($this->shop->id, $how, $said), 'handle']);
            $this->enter();

            return $claim->refresh()->state;
        };
        PayNumber::query()->create(['how' => 'rocket', 'kind' => 'personal', 'number' => self::NAGAD]);
        self::assertSame('yes', $meets('7OABC2I4', '70ABC214', '01812000001', '0001'));
        self::assertSame('waiting', $meets('81ABC234', '81ABC234', '01812000001', '001'));
        self::assertSame('yes', $meets('1234567801', '1234567801', '018120000017', '0001', 'rocket'));
        self::assertSame('yes', $meets('1234567802', '1234567802', '018120000017', '0017', 'rocket'));
        // The number of the shop is another one by now.
        $claim = $this->claim($this->written(), trx: '91ABC234');
        PayNumber::query()->where('how', 'nagad')->update(['number' => '01712000009']);
        $this->hears(['trx' => '91ABC234']);
        $this->match('91ABC234');
        self::assertSame('waiting', $claim->refresh()->state);
    }

    public function test_a_time_that_cannot_be_true_is_never_made_newer(): void
    {
        $now = $this->clockNow();
        foreach (['just now' => [$now - 60, $now - 60], 'came late through the network' => [$now - 5 * 86400, $now - 5 * 86400], 'ahead by hours' => [$now + 21600, 0], 'years ago' => [1000, 0], 'older than we keep' => [$now - 15 * 86400, 0], 'far ahead' => [$now + 90000000, 0]] as $why => [$at, $then]) {
            $order = $this->written();
            $trx = 'CLOCK'.(1000 + $order->id);
            $claim = $this->claim($order, trx: $trx);
            $this->hears(['trx' => $trx, 'at' => $at])->assertOk();
            self::assertEqualsWithDelta($then, PayText::query()->where('trx', $trx)->firstOrFail()->sent_at->getTimestamp(), 5, $why);
            $this->match($trx);
            self::assertSame($why === 'just now' ? 'yes' : 'waiting', $claim->refresh()->state, $why);
        }
    }

    public function test_a_phone_that_may_not_read_is_shown(): void
    {
        $this->sends(['texts' => [], 'reads' => false])->assertOk();
        $this->actingAs($this->owner)->get("/s/{$this->shop->slug}/pay")->assertInertia(fn ($page) => $page->where('phones.0.deaf', true));
        $this->enter();
        $this->sends(['texts' => [], 'reads' => true])->assertOk();
        self::assertTrue(PayPhone::query()->firstOrFail()->reads);
    }

    public function test_too_many_lines_are_not_said_to_be_taken_and_repeats_cost_nothing(): void
    {
        $line = fn (int $i) => ['how' => 'nagad', 'trx' => 'MANY'.(1000 + $i), 'came' => 57000, 'end' => '0001', 'at' => $this->clockNow()];
        $this->sends(['texts' => array_map($line, range(1, 51))])->assertStatus(422);
        self::assertSame(0, PayText::query()->count());
        $this->sends(['texts' => array_map($line, range(1, 50))])->assertOk();
        self::assertSame(50, PayText::query()->count());
    }

    public function test_the_sixth_phone_is_told_so_and_the_code_stays(): void
    {
        foreach (range(2, 5) as $_) {
            $this->joined();
        }
        $code = $this->fresh();
        $this->postJson('/hooks/pay-phone/join', ['code' => $code, 'name' => 'Six'])->assertStatus(409);
        $this->enter();
        app(PhoneCode::class)->off((int) PayPhone::query()->value('id'));
        $this->postJson('/hooks/pay-phone/join', ['code' => $code, 'name' => 'Six'])->assertOk();
    }

    public function test_wrong_keys_do_not_hold_up_a_right_one(): void
    {
        foreach (range(1, 130) as $i) {
            $this->sends([], hash('sha256', "wrong $i"));
        }
        $this->hears()->assertOk();
        $this->postJson('/hooks/pay-phone', ['texts' => str_repeat('a', 40000)])->assertStatus(413);
    }

    public function test_the_same_message_again_and_again_is_one_and_its_sum_stays(): void
    {
        foreach (range(1, 20) as $_) {
            $this->sends(['texts' => array_fill(0, 50, ['how' => 'nagad', 'trx' => '71ABC234', 'came' => 57000, 'end' => '0001', 'at' => $this->clockNow()])])->assertOk();
        }
        $this->hears(['came' => 99000])->assertOk();
        self::assertSame([57000], PayText::query()->pluck('came')->all());
        Queue::assertPushed(MatchText::class, 1);
    }

    public function test_nothing_but_the_shape_is_taken(): void
    {
        foreach ([['how' => 'paypal'], ['how' => ['nagad']], ['trx' => 'no number here'], ['trx' => str_repeat('A1', 40)], ['came' => -57000], ['came' => 0], ['came' => '57000'], ['came' => 570.5], ['came' => 100_000_000_01],
            ['at' => 'now'], ['end' => 'abcd'], ['end' => '01812000001'], ['end' => 1]] as $bad) {
            $this->hears($bad)->assertOk()->assertExactJson(['status' => 'ok']);
        }
        foreach ([['texts' => 'x'], ['texts' => ['x', null, 5]], ['texts' => null], []] as $body) {
            $this->sends($body)->assertOk();
        }
        self::assertSame(0, PayText::query()->count());
        $this->call('POST', '/hooks/pay-phone', server: ['HTTP_AUTHORIZATION' => "Bearer $this->key"], content: 'not json')->assertStatus(400);
        $this->call('POST', '/hooks/pay-phone', server: ['HTTP_AUTHORIZATION' => "Bearer $this->key"], content: str_repeat(' ', 40000))->assertStatus(413);
    }

    public function test_only_the_right_key_opens_and_only_its_own_shop(): void
    {
        $other = $this->shop($this->person('+8801712000099', 'Stranger'), 'other');
        $claim = $this->claim($this->written());
        foreach (['', 'x', str_repeat('a', 64), hash('sha256', $this->key), strtoupper($this->key), $this->key.'0', "$this->key' or 1=1"] as $key) {
            $this->hears(key: $key)->assertStatus(401);
        }
        $this->postJson('/hooks/pay-phone', [])->assertStatus(401);
        self::assertSame(0, PayText::query()->count());

        $theirs = app(Tenant::class)->run($other, fn () => app(PhoneCode::class)->make($other, (int) DB::table('shop_members')->where('role', 'owner')->value('user_id')));
        $key = (string) $this->postJson('/hooks/pay-phone/join', ['code' => $theirs])->assertOk()->json('key');
        $this->hears(key: $key)->assertOk();
        app()->call([new MatchText($other->id, 'nagad', '71ABC234'), 'handle']);
        $this->match();
        self::assertSame([0, 'waiting'], [PayText::query()->count(), $claim->refresh()->state]);
    }

    public function test_a_code_works_once_and_not_for_long(): void
    {
        $join = fn (mixed $code) => $this->postJson('/hooks/pay-phone/join', ['code' => $code, 'name' => '<b>Phone</b>']);
        $code = $this->fresh();
        $join(substr($code, 0, 4).' - '.strtolower(substr($code, 4)))->assertOk()->assertJsonStructure(['key', 'shop']);
        $join($code)->assertStatus(422);
        $this->enter();
        self::assertSame('bPhoneb', PayPhone::query()->orderByDesc('id')->value('name'));
        Queue::assertPushed(TellOfPhone::class, 2);

        $first = $this->fresh();
        $second = $this->fresh();
        $join($first)->assertStatus(422);
        foreach ([null, 5, [], '', str_repeat('A', 5000)] as $bad) {
            $join($bad)->assertStatus(422);
        }
        $this->enter();
        DB::table('pay_phone_codes')->delete();
        DB::table('pay_phone_codes')->insert(['shop_id' => $this->shop->id, 'user_id' => $this->owner->id, 'code_hash' => PhoneCode::hash($second), 'ends_at' => '2020-01-01']);
        $join($second)->assertStatus(422);
        $this->enter();
        self::assertSame(2, PayPhone::query()->count());
    }

    public function test_guessing_codes_comes_to_an_end(): void
    {
        $last = 0;
        foreach (range(1, 12) as $_) {
            $last = $this->postJson('/hooks/pay-phone/join', ['code' => 'ABCD2345'])->getStatusCode();
        }
        self::assertSame(429, $last);
    }

    public function test_a_phone_that_was_taken_off_or_left_is_not_heard(): void
    {
        $phone = PayPhone::query()->firstOrFail();
        $this->actingAs($this->owner)->delete("/s/{$this->shop->slug}/pay/phones/$phone->id")->assertRedirect("/s/{$this->shop->slug}/pay");
        $this->hears()->assertStatus(401);

        $again = $this->joined();
        $this->sends([], $again, '/leave')->assertOk();
        $this->hears(key: $again)->assertStatus(401);
        self::assertSame(0, PayPhone::working()->count());

        $third = $this->joined();
        $this->shop->update(['status' => 'closed']);
        $this->hears(key: $third)->assertStatus(401);
        $this->postJson('/hooks/pay-phone/join', ['code' => $this->fresh()])->assertStatus(422);
    }

    public function test_the_whole_door_can_be_shut(): void
    {
        $this->hears();
        $claim = $this->claim($this->written());
        config(['poshora.pay_phones.on' => false]);
        $this->hears()->assertNotFound();
        $this->match();
        self::assertSame('waiting', $claim->refresh()->state);
    }

    public function test_only_the_owner_with_a_key_adds_a_phone_and_reads_the_code_once(): void
    {
        $url = "/s/{$this->shop->slug}/pay";
        $manager = $this->person('+8801712000088', 'Manager');
        $this->seat($this->shop, $manager, Role::Manager);
        $this->withKey($manager);
        $this->actingAs($manager)->withSession(['proved_at' => $this->clockNow()])->post("$url/phones")->assertForbidden();
        $phone = PayPhone::query()->value('id');
        $this->actingAs($manager)->delete("$url/phones/$phone")->assertForbidden();

        $this->withKey($this->owner);
        $this->actingAs($this->owner)->withSession(['proved_at' => null])->post("$url/phones")->assertRedirect('/prove');
        $this->withSession(['proved_at' => $this->clockNow()])->post("$url/phones")->assertRedirect($url);
        $code = '';
        $this->get($url)->assertInertia(function ($page) use (&$code) {
            $code = $page->toArray()['props']['code'];

            return $page->has('phones', 1);
        });
        self::assertMatchesRegularExpression('/^[2-9A-HJKMNP-Z]{8}$/', $code);
        $this->get($url)->assertInertia(fn ($page) => $page->where('code', null));
        $this->postJson('/hooks/pay-phone/join', ['code' => $code])->assertOk();
    }

    public function test_the_shop_sees_when_a_phone_is_silent_or_does_not_understand(): void
    {
        $this->sends(['strange' => 'nagad'])->assertOk();
        $this->sends(['strange' => 'I am a private message'])->assertOk();
        $url = "/s/{$this->shop->slug}/pay";
        $this->actingAs($this->owner)->get($url)->assertInertia(fn ($page) => $page->where('phones.0.strange', 'nagad')->where('phones.0.silent', false));
        $this->enter();
        PayPhone::query()->firstOrFail()->update(['heard_at' => now()->subDays(2)]);
        $this->get($url)->assertInertia(fn ($page) => $page->where('phones.0.silent', true));
    }

    public function test_the_database_makes_no_phone_and_no_money_without_its_rules(): void
    {
        self::assertSame('42501', $this->code(fn () => DB::table('pay_phones')->insert(['shop_id' => $this->shop->id, 'name' => 'x', 'key_hash' => str_repeat('a', 64)])));
        self::assertSame('42501', $this->code(fn () => DB::table('pay_phones')->update(['key_hash' => str_repeat('a', 64)])));
        self::assertSame('42501', $this->code(fn () => DB::table('pay_texts')->update(['came' => 1])));
        $claim = $this->claim($this->written());
        self::assertSame('PS009', $this->code(fn () => $claim->update(['state' => 'yes', 'came' => 57000, 'by_itself' => true])));
        self::assertSame(hash('sha256', $this->key), DB::table('pay_phones')->value('key_hash'), 'only its print is kept');
    }
}
