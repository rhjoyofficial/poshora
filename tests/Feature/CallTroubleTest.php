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
use Inertia\Testing\AssertableInertia as Page;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\PlanCase;

/** What goes wrong with calls: odd news, lost ends, strangers who only ring, and people who want to be forgotten. */
final class CallTroubleTest extends PlanCase
{
    /** @var list<string> */
    protected array $connectionsToTransact = ['owner'];

    private const BUYER = '+8801819336200';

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

    public function test_an_absurd_length_or_any_other_fault_does_not_keep_the_money(): void
    {
        $before = $this->left();
        $call = $this->start();
        $this->tell($call, 'done', 3_000_000_000);
        $this->assertSame(['done', 86400, 0], [$this->one($call)->state, $this->one($call)->seconds, $this->left()], 'never more than was held');

        $this->in(fn () => DB::select("select move_money(?, 'gift', 1000)", [$this->shop->id]));
        $this->company(fn () => null, fn () => throw new RuntimeException('time is over'));
        $call = $this->start();
        $this->askFor($call);
        $this->assertSame('ringing', $this->one($call)->state);
        $this->travel(61)->minutes();
        $this->askFor($call);
        $this->assertSame(['unsure', $before], [$this->one($call)->state, $this->left()]);
        $this->start();
    }

    public function test_news_that_overtakes_the_question_makes_no_free_call(): void
    {
        $key = (string) Str::uuid();
        $this->knock($key, 'ringing')->assertOk();
        $this->knock($key, 'asks')->assertExactJson(['ring' => [$this->owner->phone], 'minutes' => 5, 'record' => false]);
        $this->assertSame(500, $this->left());
        $this->knock($key, 'done', 130);
        $this->assertSame(700, $this->left());

        $this->knock($over = (string) Str::uuid(), 'missed');
        $this->knock($over, 'asks')->assertJson(['ring' => [], 'minutes' => 0]);
    }

    public function test_one_who_only_rings_leaves_room_for_the_next(): void
    {
        $this->knock((string) Str::uuid(), 'asks')->assertJson(['minutes' => 5]);
        $this->knock((string) Str::uuid(), 'asks', more: ['phone' => '01812000001'])->assertJson(['ring' => [$this->owner->phone], 'minutes' => 2]);
        $this->assertSame(300, $this->left());

        // The same number: a second time at once, because its end may come later than the next call. Not a third time.
        $this->knock((string) Str::uuid(), 'asks')->assertJson(['ring' => [$this->owner->phone]]);
        $this->knock((string) Str::uuid(), 'asks')->assertJson(['ring' => []]);
        $this->assertSame(1, $this->in(fn () => Call::missed()->count()));
    }

    public function test_the_same_number_rings_ten_times_an_hour(): void
    {
        foreach (range(1, 11) as $n) {
            $this->knock($key = (string) Str::uuid(), 'asks')->assertJson(['ring' => $n > 10 ? [] : [$this->owner->phone]]);
            $this->knock($key, 'missed');
        }
        $this->knock((string) Str::uuid(), 'asks', more: ['phone' => '01812000001'])->assertJson(['ring' => [$this->owner->phone]]);
    }

    public function test_lost_ends_do_not_keep_the_next_callers_away(): void
    {
        $this->in(fn () => DB::select("select move_money(?, 'gift', 100000)", [$this->shop->id]));
        $ask = fn (int $n) => $this->knock((string) Str::uuid(), 'asks', more: ['phone' => "0181200000$n"])->json('ring');
        foreach (range(1, 5) as $n) {
            $this->assertSame([$this->owner->phone], $ask($n));
        }
        $this->assertSame([], $ask(6));
        $this->in(fn () => DB::table('calls')->update(['created_at' => DB::raw("now() - interval '21 minutes'")]));
        $this->assertSame([$this->owner->phone], $ask(7));
    }

    public function test_calls_that_never_rang_do_not_use_up_the_day(): void
    {
        $this->company(fn () => throw new CallFailed(true), fn () => null);
        foreach (range(1, 6) as $n) {
            $this->assertSame('company', $this->refused());
        }
        $this->company(fn () => null, fn () => null);
        $this->assertSame('ringing', $this->start()->state);
    }

    public function test_in_a_closed_shop_a_call_is_over_at_once(): void
    {
        $this->in(fn () => DB::table('shops')->where('id', $this->shop->id)->update(['status' => 'closed']));
        $this->knock((string) Str::uuid(), 'asks')->assertJson(['ring' => []]);
        $this->assertSame([1, 0], [$this->in(fn () => Call::missed()->count()), $this->in(fn () => Call::query()->whereNull('ended_at')->count())]);
    }

    public function test_with_the_last_order_the_calls_and_what_was_said_go_too(): void
    {
        $order = $this->in(function () {
            $order = $this->written();
            DB::table('orders')->where('id', $order->id)->update(['phone2' => '+8801812000001']);

            return $order;
        });
        $keep = fn (): array => $this->in(fn () => Call::query()->orderBy('id')->pluck('phone')->all());
        foreach (['01819336200', '01812000001', '01812000002'] as $phone) {
            $this->knock((string) Str::uuid(), 'done', 20, ['phone' => $phone]);
        }
        $key = $this->in(fn () => Call::query()->where('phone', self::BUYER)->value('key'));
        $this->in(function (): void {
            DB::table('calls')->where('phone', self::BUYER)->update(['note' => 'House 14']);
            DB::table('call_sounds')->insert(['shop_id' => $this->shop->id, 'call_id' => Call::query()->where('phone', self::BUYER)->value('id'), 'ref' => 'x', 'name' => 'a.wav', 'next_ask_at' => null]);
        });
        $bin = fn (int $id) => $this->in(function () use ($id): void {
            DB::table('orders')->where('id', $id)->update(['state' => 'cancelled', 'binned_at' => now()->subDays(31)]);
            DB::statement('set constraints all immediate');
            DB::select('select * from forget_binned(10)');
        });

        // A second order of the same buyer, without the second number: only that number is not known any more.
        $last = $this->in(fn () => $this->written()->id);
        $bin($order->id);
        $this->assertSame([self::BUYER, '+8801812000002'], $keep());
        $bin($last);
        $this->assertSame(['+8801812000002'], $keep(), 'a stranger is no buyer and stays his 400 days');
        $this->assertSame([0, ['a.wav']], [$this->in(fn () => DB::table('call_sounds')->count()), DB::table('lost_sounds')->pluck('name')->all()]);

        $this->knock($key, 'done', 20, ['sound' => 'x', 'noticed' => true])->assertOk();
        $this->knock($key, 'asks')->assertJson(['ring' => []]);
        $this->assertSame(['+8801812000002'], $keep(), 'told once more, and not written again');
    }

    public function test_a_call_that_somebody_still_needs_goes_later(): void
    {
        $order = $this->in(fn () => $this->written()->id);
        $this->knock($old = (string) Str::uuid(), 'done', 20);
        // The number on the order was put right after that call.
        $this->in(fn () => DB::table('orders')->where('id', $order)->update(['phone' => '+8801812000005']));
        $this->knock($waits = (string) Str::uuid(), 'missed');
        $this->knock($open = (string) Str::uuid(), 'talking', more: ['phone' => '01812000005']);
        $this->in(function () use ($order): void {
            DB::table('orders')->where('id', $order)->update(['state' => 'cancelled', 'binned_at' => now()->subDays(31)]);
            DB::statement('set constraints all immediate');
            DB::select('select * from forget_binned(10)');
        });
        $there = fn (): array => $this->in(fn () => Call::query()->orderBy('id')->pluck('key')->all());
        $this->assertSame([$waits, $open], $there());
        $this->assertSame(1, $this->in(fn () => Call::missed()->count()));

        $this->in(fn () => Call::missed()->update(['seen_at' => now()]));
        DB::select('select forget_old_calls()');
        $this->assertSame([$open], $there());
        $this->knock($open, 'done', 30);
        DB::select('select forget_old_calls()');
        $this->assertSame([], $there());
    }

    public function test_a_call_that_rang_and_then_failed_counts(): void
    {
        foreach (range(1, 5) as $n) {
            $this->tell($this->start(), 'failed');
        }
        $this->assertSame('buyer', $this->refused());
    }

    public function test_people_who_hide_their_number_are_not_one_person(): void
    {
        $this->in(fn () => DB::select("select move_money(?, 'gift', 100000)", [$this->shop->id]));
        foreach (range(1, 4) as $n) {
            $this->knock((string) Str::uuid(), 'asks', more: ['phone' => null])->assertJson(['ring' => $n > 3 ? [] : [$this->owner->phone]]);
        }
        $this->knock((string) Str::uuid(), 'asks')->assertJson(['ring' => [$this->owner->phone]]);
    }

    public function test_a_desk_is_one_person_and_cannot_be_called_from_here(): void
    {
        foreach (['0255012345', '+88 02 55012345', '+880255012345'] as $typed) {
            $this->knock((string) Str::uuid(), 'missed', more: ['phone' => $typed]);
        }
        $this->assertSame(1, $this->in(fn () => Call::waiting()));
        $this->actingAs($this->owner)->get('/s/rongdhonu/calls')->assertInertia(fn (Page $on) => $on->where('rows.0.can', false)->where('rows.0.phone', '0255012345')->where('rows.0.times', 3));
    }

    public function test_the_customer_shows_calls_from_the_second_number(): void
    {
        $customer = $this->in(function (): int {
            $order = $this->written();
            DB::table('orders')->where('id', $order->id)->update(['phone2' => '+8801812000001']);

            return (int) $order->customer_id;
        });
        $this->knock((string) Str::uuid(), 'missed', more: ['phone' => '01812000001']);
        $this->actingAs($this->owner)->get("/s/rongdhonu/customers/$customer")->assertInertia(fn (Page $on) => $on->where('calls.missed', 1)->has('calls.rows', 1));
    }

    public function test_a_number_of_a_person_is_never_the_number_of_a_shop(): void
    {
        $this->shop($this->person('+8801711111119'), 'nokshi');
        $this->assertSame(1, Artisan::call('calls:line', ['shop' => 'nokshi', 'number' => '01711111113']));
        $this->expectExceptionMessage('lines_number');
        $this->in(fn () => DB::table('call_lines')->update(['number' => '+8801711111113']));
    }

    public function test_no_way_back_while_there_is_any_call(): void
    {
        $this->knock((string) Str::uuid(), 'missed');
        $this->in(fn () => DB::table('call_lines')->delete());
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
