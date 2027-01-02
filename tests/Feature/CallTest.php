<?php

namespace Tests\Feature;

use App\Modules\Calls\Actions\StartCall;
use App\Modules\Calls\CallFailed;
use App\Modules\Calls\CallRefused;
use App\Modules\Calls\Contracts\PhoneCompany;
use App\Modules\Calls\Jobs\AskCall;
use App\Modules\Calls\Models\Call;
use App\Modules\Calls\Outside\PracticePhones;
use App\Modules\Calls\Told;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\PlanCase;

/** Calls made and come in. The database writes down how they go and what they cost. */
final class CallTest extends PlanCase
{
    /** @var list<string> */
    protected array $connectionsToTransact = ['owner'];

    private const BUYER = '+8801819336200';

    private const LINE = '+8809617000001';

    protected function setUp(): void
    {
        parent::setUp();
        // The database knows only the true clock.
        Carbon::setTestNow();
        Cache::flush();
        $this->assertSame(0, Artisan::call('calls:line', ['shop' => $this->shop->slug, 'number' => '09617 000001']));
    }

    protected function rights(): void
    {
        config(['database.default' => 'owner']);
    }

    public function test_a_call_rings_the_person_first_and_costs_its_minutes(): void
    {
        $before = $this->left();
        $call = $this->start();
        $this->assertSame(['ringing', 10, $before - 1000], [$call->state, $call->minutes, $this->left()], 'with BDT 10 a call lasts ten minutes');

        $this->tell($call, 'talking');
        $this->tell($call, 'done', 61);
        $this->assertSame(['done', 61, $before - 200], [$this->one($call)->state, $this->one($call)->seconds, $this->left()], 'two minutes have begun');

        // The same once more, late news and another end change nothing.
        foreach ([['done', 61], ['ringing', 0], ['missed', 0], ['done', 600]] as [$state, $seconds]) {
            $this->tell($call, $state, $seconds);
        }
        $this->assertSame(['done', 61, $before - 200], [$this->one($call)->state, $this->one($call)->seconds, $this->left()]);
    }

    public function test_a_buyer_who_does_not_answer_costs_nothing_and_a_long_call_never_more_than_was_held(): void
    {
        $before = $this->left();
        $this->tell($this->start(), 'missed');
        $this->assertSame($before, $this->left());

        $this->tell($this->start(), 'done', 50_000);
        $this->assertSame(0, $this->left());
        $this->assertSame('money', $this->refused());
        $this->assertSame(2, $this->in(fn () => Call::query()->count()), 'what was refused leaves no call');
    }

    public function test_the_shop_has_a_number_of_its_own_and_calls_nobody_twice_at_once(): void
    {
        $this->start();
        $this->assertSame('busy', $this->refused());
        $this->assertSame('self', $this->refused((string) $this->owner->phone));

        $other = $this->shop($this->person('+8801711111119'), 'nokshi');
        $this->assertSame('line', $this->refused(shop: $other));
        $this->assertSame(1, Artisan::call('calls:line', ['shop' => 'nokshi', 'number' => self::LINE]));
        $this->assertSame(1, Artisan::call('calls:line', ['shop' => 'nokshi', 'number' => '999']));
    }

    public function test_the_same_buyer_is_not_called_all_day(): void
    {
        foreach (range(1, 5) as $n) {
            $this->tell($this->start(), 'missed');
        }
        $this->assertSame('buyer', $this->refused());
    }

    public function test_when_the_company_says_no_or_nothing(): void
    {
        $before = $this->left();
        $this->company(fn () => throw new CallFailed(true), fn () => null);
        $this->assertSame('company', $this->refused());
        $this->assertSame([$before, 'failed'], [$this->left(), $this->in(fn () => Call::query()->firstOrFail()->state)]);

        // It may be ringing now. So the money stays away until we know.
        $this->company(fn () => throw new CallFailed(false), fn () => throw new CallFailed(false));
        $call = $this->start();
        $this->assertSame(['starting', $before - 1000], [$call->state, $this->left()]);
        $this->assertSame([], DB::select('select * from calls_to_ask()'));
        $this->travel(61)->seconds();
        $this->in(fn () => DB::table('calls')->where('id', $call->id)->update(['ask_at' => DB::raw("date_trunc('second', now())")]));
        $this->assertCount(1, DB::select('select * from calls_to_ask()'));
        $this->assertSame([], DB::select('select * from calls_to_ask()'), 'each one is given out once');

        $this->askFor($call);
        $this->assertSame('starting', $this->one($call)->state);
        $this->travel(7)->hours();
        $this->askFor($call);
        $this->assertSame(['unsure', $before], [$this->one($call)->state, $this->left()]);
        Artisan::call('calls:look');
        $this->assertStringContainsString($this->one($call)->key, Artisan::output());
        $this->assertSame(1, DB::scalar('select calls from waits_for_us()'));

        // It comes out in the end. What was given back is not taken again.
        $this->tell($call, 'done', 120);
        $this->assertSame(['done', 120, $before], [$this->one($call)->state, $this->one($call)->seconds, $this->left()]);

        // They do not know it at all: it never rang.
        $this->company(fn () => throw new CallFailed(false), fn () => null);
        $lost = $this->start();
        $this->askFor($lost);
        $this->assertSame(['failed', $before], [$this->one($lost)->state, $this->left()]);
    }

    public function test_a_missed_call_stands_on_the_right_order(): void
    {
        [$old, $new] = [$this->written()->id, $this->written()->id];
        $key = (string) Str::uuid();
        $this->knock($key, 'asks')->assertOk()->assertExactJson(['ring' => [$this->owner->phone], 'minutes' => 5, 'record' => false]);
        $this->knock($key, 'asks')->assertJson(['minutes' => 5]);
        $this->assertSame(500, $this->left(), 'asked twice, held once, and half of it stays for others');
        $this->knock($key, 'missed')->assertOk();
        $call = $this->in(fn () => Call::missed()->sole());
        $this->assertSame(['in', self::BUYER, $new, 1000], [$call->way, $call->phone, $call->order_id, $this->left()]);

        // Once the newer one is over, the open one is meant.
        $this->in(fn () => DB::table('orders')->where('id', $new)->update(['state' => 'cancelled']));
        $this->knock($again = (string) Str::uuid(), 'missed');
        $this->assertSame($old, $this->in(fn () => Call::query()->where('key', $again)->sole()->order_id));

        // The shop calls back and they talk: nobody has to look after the missed ones any more.
        $this->tell($this->start(), 'done', 30);
        $this->assertSame(0, $this->in(fn () => Call::missed()->count()));
    }

    public function test_who_is_rung_and_who_took_it(): void
    {
        [$helper, $packer] = [$this->seat($this->shop, $this->person('+8801711111112'), Role::OrderStaff), $this->seat($this->shop, $this->person('+8801711111113'), Role::Packer)];
        $stranger = $this->seat($this->shop($this->person('+8801711111114'), 'nokshi'), $this->person('+8801711111115'), Role::OrderStaff);
        $this->in(fn () => DB::table('call_lines')->update(['ring' => json_encode([$packer->id, $stranger->id, $helper->id])]));
        $key = (string) Str::uuid();
        $this->knock($key, 'asks')->assertJsonPath('ring', ['+8801711111112']);
        $this->knock($key, 'done', 30, ['took' => '01711111112']);
        $this->assertSame($helper->user_id, $this->in(fn () => Call::query()->sole()->user_id));
    }

    public function test_without_money_or_when_closed_nobody_is_rung_but_the_call_is_seen(): void
    {
        $this->in(fn () => DB::table('use_prices')->where('what', 'call')->update(['price' => 2000]));
        $this->knock((string) Str::uuid(), 'asks')->assertExactJson(['ring' => [], 'minutes' => 0, 'record' => false]);
        $this->assertSame([1, 1000], [$this->in(fn () => Call::missed()->count()), $this->left()]);

        $this->in(fn () => DB::table('shops')->where('id', $this->shop->id)->update(['status' => 'closed']));
        $this->knock($key = (string) Str::uuid(), 'asks')->assertExactJson(['ring' => [], 'minutes' => 0, 'record' => false]);
        $this->knock($key, 'missed');
        $this->assertSame(2, $this->in(fn () => Call::missed()->count()));
    }

    public function test_the_door_opens_only_for_the_company(): void
    {
        $text = (string) json_encode(['key' => (string) Str::uuid(), 'way' => 'in', 'state' => 'missed', 'line' => self::LINE]);
        $this->call('POST', '/hooks/calls', server: ['HTTP_X-Practice-Sign' => 'wrong', 'CONTENT_TYPE' => 'application/json'], content: $text)->assertStatus(401);
        $this->knock('not-a-key', 'missed')->assertStatus(400);
        $this->knock((string) Str::uuid(), 'asks', more: ['line' => '09617999999'])->assertExactJson(['ring' => [], 'minutes' => 0, 'record' => false]);
        $this->knock((string) Str::uuid(), 'missed', more: ['way' => 'out'])->assertOk();
        $this->assertSame(0, $this->in(fn () => Call::query()->count()));

        // A hidden number, one from abroad, and words in place of a number.
        foreach ([[null, null], ['+44 20 7946 0958', '+442079460958'], ['<b>x</b>', null]] as [$typed, $kept]) {
            $this->knock($key = (string) Str::uuid(), 'missed', more: ['phone' => $typed]);
            $this->assertSame($kept, $this->in(fn () => Call::query()->where('key', $key)->sole()->phone));
        }

        config(['poshora.calls.driver' => 'off']);
        $this->knock((string) Str::uuid(), 'missed')->assertStatus(401);
    }

    public function test_the_website_cannot_write_how_a_call_went(): void
    {
        $call = $this->start();
        foreach (['state', 'seconds', 'minutes', 'held_move', 'phone', 'way', 'ended_at', 'sound_gone'] as $column) {
            $this->assertFalse(DB::scalar("select has_column_privilege('poshora_app', 'calls', ?, 'update')", [$column]), $column);
        }
        foreach ([['call_lines', 'insert'], ['call_lines', 'delete'], ['calls', 'delete']] as [$table, $right]) {
            $this->assertFalse(DB::scalar("select has_table_privilege('poshora_app', ?, ?)", [$table, $right]), "$right $table");
        }
        $this->assertFalse(DB::scalar("select has_column_privilege('poshora_app', 'call_lines', 'number', 'update')"));
        foreach (['ring', 'record'] as $column) {
            $this->assertTrue(DB::scalar("select has_column_privilege('poshora_app', 'call_lines', ?, 'update')", [$column]));
        }
        foreach (['order_id', 'user_id', 'note', 'seen_at', 'ask_at'] as $column) {
            $this->assertTrue(DB::scalar("select has_column_privilege('poshora_app', 'calls', ?, 'update')", [$column]));
        }
        // Another shop does not reach it, neither the line nor the money.
        $other = $this->shop($this->person('+8801711111119'), 'nokshi');
        $this->expectExceptionMessage('No such call in this shop');
        app(Tenant::class)->run($other, fn () => DB::select("select move_call(?, 'missed')", [$call->id]));
    }

    public function test_nobody_goes_back_to_an_older_version_while_a_shop_has_a_number(): void
    {
        $this->expectExceptionMessage('the older version does not know');
        $this->in(fn () => (require database_path('migrations/2027_01_16_000001_create_calls.php'))->down());
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function in(Closure $work): mixed
    {
        $this->enter();

        return $work();
    }

    private function start(): Call
    {
        return $this->in(fn () => app(StartCall::class)($this->owner, self::BUYER));
    }

    private function refused(string $phone = self::BUYER, ?Shop $shop = null): string
    {
        try {
            app(Tenant::class)->run($shop ?? $this->shop, fn () => app(StartCall::class)($this->owner, $phone));
        } catch (CallRefused $e) {
            return $e->reason;
        }
        $this->fail('The call was made.');
    }

    private function one(Call $call): Call
    {
        return $this->in(fn () => Call::query()->findOrFail($call->id));
    }

    private function askFor(Call $call): void
    {
        app()->call([new AskCall($this->shop->id, $call->id), 'handle']);
    }

    /**
     * @param  Closure(): mixed  $start
     * @param  Closure(): ?Told  $look
     */
    private function company(Closure $start, Closure $look): void
    {
        $this->app->instance(PhoneCompany::class, new class($start, $look) implements PhoneCompany
        {
            public function __construct(private readonly Closure $start, private readonly Closure $look) {}

            public function isThere(): bool
            {
                return true;
            }

            public function start(string $key, string $line, string $first, string $then, int $minutes, bool $record): void
            {
                ($this->start)();
            }

            public function look(string $key): ?Told
            {
                return ($this->look)();
            }

            public function hear(Request $request): ?Told
            {
                return (new PracticePhones)->hear($request);
            }

            public function answer(array $phones, int $minutes, bool $record): JsonResponse
            {
                return (new PracticePhones)->answer($phones, $minutes, $record);
            }

            public function sound(string $ref): ?string
            {
                return ($this->look)();
            }
        });
    }

    private function tell(Call $call, string $state, int $seconds = 0): void
    {
        $this->knock($call->key, $state, $seconds, ['way' => 'out'])->assertOk();
    }

    /**
     * @param  array<string, mixed>  $more
     * @return TestResponse<Response>
     */
    private function knock(string $key, string $state, int $seconds = 0, array $more = []): TestResponse
    {
        $text = (string) json_encode($more + ['key' => $key, 'way' => 'in', 'state' => $state, 'line' => '09617000001', 'phone' => '01819336200', 'seconds' => $seconds]);

        return $this->call('POST', '/hooks/calls', server: ['HTTP_X-Practice-Sign' => PracticePhones::sign($text), 'CONTENT_TYPE' => 'application/json'], content: $text);
    }

    private function left(): int
    {
        return $this->in(fn () => (int) DB::scalar('select wallet_left()'));
    }
}
