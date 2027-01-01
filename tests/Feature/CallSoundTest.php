<?php

namespace Tests\Feature;

use App\Modules\Calls\Actions\HearCall;
use App\Modules\Calls\Actions\StartCall;
use App\Modules\Calls\Contracts\PhoneCompany;
use App\Modules\Calls\Jobs\TakeSound;
use App\Modules\Calls\Models\Call;
use App\Modules\Calls\Models\CallLine;
use App\Modules\Calls\Models\CallSound;
use App\Modules\Calls\Outside\PracticePhones;
use App\Modules\Calls\SoundStore;
use App\Modules\Calls\Told;
use App\Modules\Shops\Enums\Role;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Page;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Tests\PlanCase;

/** Nobody is recorded in secret, few may listen, and nothing stays longer than promised. */
final class CallSoundTest extends PlanCase
{
    /** @var list<string> */
    protected array $connectionsToTransact = ['owner'];

    private const BUYER = '+8801819336200';

    private const HOME = '/s/rongdhonu';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow();
        Cache::flush();
        Storage::fake(SoundStore::DISK);
        $this->assertSame(0, Artisan::call('calls:line', ['shop' => $this->shop->slug, 'number' => '09617 000001']));
    }

    protected function rights(): void
    {
        config(['database.default' => 'owner']);
    }

    public function test_only_the_owner_turns_it_on_and_only_then_with_the_notice_it_is_kept(): void
    {
        $manager = $this->person('+8801711111112');
        $this->seat($this->shop, $manager, Role::Manager);
        $this->actingAs($manager)->post(self::HOME.'/calls/record', ['on' => true])->assertForbidden();
        $this->get(self::HOME.'/calls')->assertInertia(fn (Page $on) => $on->where('records', null)->where('start.record', false));

        // Off: what comes all the same is not written down.
        $before = $this->in(fn () => app(StartCall::class)($this->owner, self::BUYER));
        $this->actingAs($this->owner)->post(self::HOME.'/calls/record', ['on' => true])->assertRedirect()->assertSessionHasNoErrors();
        $this->hear($before, 'x', true);
        $this->assertSame(0, $this->in(fn () => CallSound::query()->count()));

        $call = $this->in(fn () => app(StartCall::class)($this->owner, self::BUYER));
        $this->assertTrue($call->record);
        foreach ([['x', false], ['', true], [str_repeat('x', 501), true]] as [$ref, $noticed]) {
            $this->hear($call, $ref, $noticed);
        }
        $this->assertSame(0, $this->in(fn () => CallSound::query()->count()), 'without the notice, or without a name for it');
        $this->hear($call, 'rec-1', true);
        $this->hear($call, 'rec-2', true);
        $this->assertSame('rec-1', $this->in(fn () => CallSound::query()->sole()->ref), 'told twice, written once');
        $this->assertSame(1, $this->in(fn () => DB::table('audit_entries')->where('action', 'calls.record')->count()));
    }

    public function test_the_company_is_told_whether_to_record(): void
    {
        $ask = fn (): mixed => $this->knock(['key' => (string) Str::uuid(), 'way' => 'in', 'state' => 'asks', 'line' => '09617000001'])->json('record');
        $this->assertFalse($ask());
        $this->in(fn () => CallLine::query()->sole()->update(['record' => true]));
        $this->in(fn () => DB::table('use_prices')->where('what', 'call')->update(['price' => 0]));
        $this->assertTrue($ask());
    }

    public function test_it_is_fetched_heard_by_few_and_each_hearing_is_written_down(): void
    {
        $sound = $this->sound();
        $this->in(fn () => $this->assertSame('waits', $sound->state()));
        $this->actingAs($this->owner)->get(self::HOME."/calls/$sound->call_id/sound")->assertNotFound();
        $this->take($sound);
        $name = (string) $this->in(fn () => $sound->refresh()->name);
        $this->assertMatchesRegularExpression('/^[a-z0-9]{40}\.wav$/', $name);
        Storage::disk(SoundStore::DISK)->assertExists($name);

        $this->get(self::HOME."/calls/$sound->call_id/sound")->assertOk()->assertHeader('Content-Type', 'audio/wav')->assertHeader('X-Content-Type-Options', 'nosniff')->assertHeader('Cache-Control', 'no-store, private');
        $this->get(self::HOME."/calls/$sound->call_id/sound", ['Range' => 'bytes=0-99'])->assertStatus(206);
        $this->assertSame(1, $this->in(fn () => DB::table('audit_entries')->where('action', 'calls.heard')->count()), 'pieces of one hearing');

        $staff = $this->person('+8801711111112');
        $this->seat($this->shop, $staff, Role::OrderStaff);
        $this->actingAs($staff)->get(self::HOME."/calls/$sound->call_id/sound")->assertForbidden();
        $this->get(self::HOME.'/calls?tab=all')->assertInertia(fn (Page $on) => $on->where('rows.0.sound', null));
        $this->delete(self::HOME."/calls/$sound->call_id/sound")->assertForbidden();

        $manager = $this->person('+8801711111113');
        $this->seat($this->shop, $manager, Role::Manager);
        $this->actingAs($manager)->get(self::HOME."/calls/$sound->call_id/sound")->assertOk();
        $this->get(self::HOME.'/calls?tab=all')->assertInertia(fn (Page $on) => $on->where('rows.0.sound', 'ready'));
        $this->delete(self::HOME."/calls/$sound->call_id/sound")->assertForbidden();

        $stranger = $this->person('+8801711111119');
        $this->shop($stranger, 'nokshi');
        $this->actingAs($stranger)->get("/s/nokshi/calls/$sound->call_id/sound")->assertNotFound();

        $this->actingAs($this->owner)->delete(self::HOME."/calls/$sound->call_id/sound")->assertRedirect()->assertSessionHasNoErrors();
        $this->in(fn () => SoundStore::dropLost());
        Storage::disk(SoundStore::DISK)->assertMissing($name);
        $this->assertSame([1, 0], $this->in(fn () => [Call::query()->count(), DB::table('lost_sounds')->count()]));
    }

    public function test_after_ninety_days_it_is_gone_and_the_call_stays(): void
    {
        $sound = $this->sound();
        $this->take($sound);
        $this->in(fn () => DB::table('call_sounds')->update(['created_at' => now()->subDays(89)]));
        DB::select('select forget_old_calls()');
        $this->assertSame(1, $this->in(fn () => CallSound::query()->count()));
        $this->in(fn () => DB::table('call_sounds')->update(['created_at' => now()->subDays(91)]));
        DB::select('select forget_old_calls()');
        SoundStore::dropLost();
        $this->assertSame([0, 1], $this->in(fn () => [CallSound::query()->count(), Call::query()->count()]));
        $this->assertSame([], Storage::disk(SoundStore::DISK)->allFiles());
    }

    public function test_what_was_deleted_does_not_come_back(): void
    {
        $sound = $this->sound();
        $call = $this->in(fn () => Call::query()->findOrFail($sound->call_id));
        $this->actingAs($this->owner)->delete(self::HOME."/calls/$call->id/sound")->assertRedirect()->assertSessionHasNoErrors();
        $this->hear($call, 'rec-1', true);
        $this->hear($call, 'rec-9', true);
        $this->assertSame([0, true], [$this->in(fn () => CallSound::query()->count()), $this->in(fn () => $call->refresh()->sound_gone)]);

        // Told for the first time when it would be gone already.
        $this->in(fn () => DB::table('calls')->where('id', $call->id)->update(['sound_gone' => false, 'created_at' => now()->subDays(91)]));
        $this->hear($call, 'rec-1', true);
        $this->assertSame(0, $this->in(fn () => CallSound::query()->count()));
    }

    public function test_half_a_recording_is_none_and_any_fault_ends_the_asking(): void
    {
        $sound = $this->sound();
        Storage::disk(SoundStore::DISK)->put('half.wav', 'RIFF');
        $this->in(fn () => $sound->update(['name' => 'half.wav', 'tries' => CallSound::MOST_TRIES - 2]));
        $broken = $this->createStub(PhoneCompany::class);
        $broken->method('sound')->willThrowException(new RuntimeException('the line broke'));
        $this->app->instance(PhoneCompany::class, $broken);
        $this->take($sound);
        $this->assertSame('waits', $this->in(fn () => $sound->refresh()->state()));
        $this->take($sound);
        $this->assertSame(['lost', null, CallSound::MOST_TRIES], $this->in(fn () => [$sound->refresh()->state(), $sound->name, $sound->tries]));
        Storage::disk(SoundStore::DISK)->assertMissing('half.wav');
    }

    public function test_what_is_no_sound_is_not_kept_and_asking_ends(): void
    {
        $sound = $this->sound();
        $this->app->bind(PhoneCompany::class, fn () => $this->saying('<html>not ready</html>'));
        foreach (range(1, CallSound::MOST_TRIES) as $n) {
            $this->assertSame('waits', $this->in(fn () => $sound->refresh()->state()));
            $this->take($sound);
        }
        $this->assertSame('lost', $this->in(fn () => $sound->refresh()->state()));
        $this->assertSame([], Storage::disk(SoundStore::DISK)->allFiles());
        $this->assertSame([], DB::select('select * from sounds_to_take()'));
    }

    public function test_the_kind_is_known_by_what_is_in_it(): void
    {
        foreach (["ID3\x04", "\xFF\xFB\x90", 'OggS', "RIFF\x00\x00\x00\x00WAVE"] as $good) {
            $this->assertNotNull(SoundStore::name($good));
        }
        foreach (['', '<script>', "\xFF\xD8\xFF", "RIFF\x00\x00\x00\x00WEBP", 'OggS'.str_repeat('x', SoundStore::MOST_BYTES)] as $bad) {
            $this->assertNull(SoundStore::name($bad));
        }
    }

    private function saying(string $bytes): PhoneCompany
    {
        $company = $this->createStub(PhoneCompany::class);
        $company->method('sound')->willReturn($bytes);

        return $company;
    }

    private function sound(): CallSound
    {
        $this->in(fn () => CallLine::query()->sole()->update(['record' => true]));
        $call = $this->in(fn () => app(StartCall::class)($this->owner, self::BUYER));
        $this->hear($call, 'rec-1', true);

        return $this->in(fn () => CallSound::query()->sole());
    }

    private function take(CallSound $sound): void
    {
        app()->call([new TakeSound($sound->shop_id, $sound->id), 'handle']);
    }

    private function hear(Call $call, string $ref, bool $noticed): void
    {
        $this->in(fn () => app(HearCall::class)->tell(new Told($call->key, 'out', 'done', null, null, 30, null, $ref, $noticed)));
    }

    /**
     * @param  array<string, string>  $what
     * @return TestResponse<Response>
     */
    private function knock(array $what): TestResponse
    {
        $text = (string) json_encode($what);

        return $this->call('POST', '/hooks/calls', server: ['HTTP_X-Practice-Sign' => PracticePhones::sign($text), 'CONTENT_TYPE' => 'application/json'], content: $text);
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
}
