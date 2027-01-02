<?php

namespace Tests\Feature;

use App\Modules\Accounts\Actions\CheckSignInCode;
use App\Modules\Messages\Contracts\SmsSender;
use App\Modules\Watching\Alarm;
use App\Modules\Watching\Beats;
use App\Modules\Watching\Fault;
use App\Modules\Watching\Jobs\Beat;
use App\Modules\Watching\Look;
use App\Modules\Watching\Outside;
use App\Modules\Watching\Watch;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\FakeSms;
use Tests\PlanCase;
use Throwable;

/** Each alarm is set off once. */
class WatchTest extends PlanCase
{
    private FakeSms $ours;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(SmsSender::class, $this->ours = new FakeSms);
        config(['poshora.watch.on' => true, 'poshora.watch.phones' => '01711000001, 01711000002', 'poshora.watch.disk' => 101]);
    }

    /** One minute later, and the queues do their work but for these. */
    private function minute(string ...$dead): void
    {
        $this->travel(1)->minutes();
        app(Watch::class)->round();
        foreach (['default', 'couriers', 'messages', 'wishes', 'imports'] as $queue) {
            in_array($queue, $dead, true) || (new Beat($queue))->handle();
        }
    }

    private function told(): string
    {
        return implode("\n", array_column($this->ours->sent, 'text'));
    }

    public function test_nobody_hears_anything_while_all_is_well(): void
    {
        for ($i = 0; $i < 40; $i++) {
            $this->minute();
        }
        $this->assertSame('', $this->told());
        $this->assertSame(0, DB::table('watch_faults')->count());
    }

    /** @return array<string, array{string, int}> */
    public static function queues(): array
    {
        return ['orders and pages' => ['default', 5], 'couriers' => ['couriers', 5], 'messages' => ['messages', 5], 'wishes' => ['wishes', 5], 'imports' => ['imports', 26]];
    }

    #[DataProvider('queues')]
    public function test_a_queue_that_stands_still_is_told_within_minutes_and_once(string $queue, int $within): void
    {
        $this->minute();
        for ($i = 0; $i < $within; $i++) {
            $this->minute($queue);
        }
        $this->assertCount(2, $this->ours->sent, 'one for each of our phones');
        $this->assertSame(['+8801711000001', '+8801711000002'], array_column($this->ours->sent, 'phone'));
        $this->assertStringContainsString("The queue $queue stands still", $this->told());

        for ($i = 0; $i < 60; $i++) {
            $this->minute($queue);
        }
        $this->assertCount(2, $this->ours->sent, 'not every minute');

        for ($i = 0; $i < 12; $i++) {
            $this->minute();
        }
        $this->assertCount(4, $this->ours->sent);
        $this->assertStringContainsString("Good again: queue.$queue.", $this->told());
    }

    public function test_a_queue_gets_one_small_job_and_not_one_every_minute(): void
    {
        config(['queue.default' => 'database']);
        $this->minute('couriers');
        $this->minute('couriers');
        $this->minute('couriers');
        $this->assertCount(1, Queue::pushed(Beat::class, fn (Beat $job) => $job->name === 'couriers' && $job->queue === 'couriers'));
        $this->assertCount(3, Queue::pushed(Beat::class, fn (Beat $job) => $job->name === 'messages' && $job->queue === 'messages'));
        $this->assertCount(3, Queue::pushed(Beat::class, fn (Beat $job) => $job->name === 'imports' && $job->connection === 'slow'));
    }

    public function test_what_goes_on_is_told_again_after_hours(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->minute('messages');
        }
        $this->assertCount(2, $this->ours->sent);
        $this->travel(6)->hours();
        $this->minute('messages');
        $this->minute('messages');
        $this->assertCount(4, $this->ours->sent);
    }

    public function test_an_outside_company_that_does_not_work_is_told(): void
    {
        for ($i = 0; $i < 4; $i++) {
            Outside::failed('pathao');
        }
        $this->minute();
        $this->assertSame('', $this->told(), 'four are a slow moment');
        Outside::failed('pathao');
        $this->minute();
        $this->assertStringContainsString('Pathao does not work just now', $this->told());
    }

    public function test_a_company_that_works_most_of_the_time_is_not_told(): void
    {
        for ($i = 0; $i < 20; $i++) {
            Outside::worked('steadfast');
            $i < 10 && Outside::failed('steadfast');
        }
        $this->minute();
        $this->assertSame('', $this->told());
    }

    public function test_when_no_sms_goes_out_the_mail_does_and_sms_is_tried_again(): void
    {
        config(['poshora.watch.mail' => 'us@poshora.test']);
        $this->ours->broken = true;
        for ($i = 0; $i < 5; $i++) {
            Outside::failed('sms');
        }
        $letters = $this->letters();
        $this->minute();
        $this->assertCount(1, $letters());
        $this->assertStringContainsString('The SMS company does not work just now', $letters()[0]);
    }

    public function test_if_nobody_could_be_reached_it_is_tried_again_after_ten_minutes(): void
    {
        $this->ours->broken = true;
        for ($i = 0; $i < 6; $i++) {
            $this->minute('wishes');
        }
        $this->assertSame(2, $this->ours->tried);
        $this->ours->broken = false;
        for ($i = 0; $i < 12; $i++) {
            $this->minute('wishes');
        }
        $this->assertCount(2, $this->ours->sent);
    }

    public function test_many_errors_are_told_as_a_number_and_nothing_of_them(): void
    {
        config(['poshora.watch.errors' => 3]);
        Log::error('The buyer Labonee with 01819336200 broke something');
        Log::error('again');
        $this->minute();
        $this->assertSame('', $this->told());
        Log::error('again');
        $this->minute();
        $this->assertStringContainsString('3 errors in the last minutes', $this->told());
        $this->assertStringNotContainsString('Labonee', $this->told());
    }

    public function test_what_is_called_critical_is_told_in_its_own_words(): void
    {
        Log::critical('bKash does not accept our own keys, so no shop can pay its bill.');
        $this->minute();
        $this->assertStringContainsString('bKash does not accept our own keys', $this->told());
    }

    public function test_many_wrong_codes_are_told(): void
    {
        config(['poshora.watch.wrong_codes' => 2]);
        for ($i = 0; $i < 2; $i++) {
            try {
                app(CheckSignInCode::class)($i + 1, '+8801711223344', '000000');
            } catch (Throwable) {
            }
        }
        $this->minute();
        $this->assertStringContainsString('2 wrong sign-in codes within an hour', $this->told());
    }

    public function test_a_full_memory_store_is_told(): void
    {
        config(['poshora.watch.memory' => 80]);
        Redis::shouldReceive('info')->with('memory')->andReturn(['used_memory' => '79', 'maxmemory' => '100'], ['used_memory' => '81', 'maxmemory' => '100'], ['used_memory' => '81', 'maxmemory' => '0']);
        $said = fn (): array => array_column(array_filter(app(Look::class)->all(), fn (Fault $one) => $one->name === 'memory'), 'text');
        $this->assertSame([], $said());
        $this->assertSame(['The memory for sign-ins and queues is 81 % full'], $said());
        $this->assertSame([], $said(), 'no limit is set');
    }

    public function test_a_full_disk_and_a_broken_job_are_told(): void
    {
        config(['poshora.watch.disk' => 0]);
        DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'messages', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()]);
        $this->minute();
        $this->assertStringContainsString('% full', $this->told());
        $this->assertStringContainsString('1 jobs broke within an hour', $this->told());
    }

    public function test_at_night_only_what_can_not_wait_is_told(): void
    {
        $this->travelTo('2027-03-20 20:00:00');
        DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'messages', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()]);
        $this->minute();
        $this->assertSame('', $this->told(), 'two at night in Dhaka');
        Log::critical('Something big.');
        $this->minute();
        $this->assertStringContainsString('Something big.', $this->told());
        $this->assertStringNotContainsString('jobs broke', $this->told());
    }

    public function test_a_day_has_an_end_of_alarms_and_the_last_one_says_so(): void
    {
        for ($i = 0; $i < 110; $i++) {
            app(Alarm::class)->send("fault $i");
        }
        $this->assertCount(Alarm::SMS_A_DAY, $this->ours->sent);
        $this->assertSame(2, substr_count($this->told(), 'This is the last SMS of this day.'));
        $this->assertStringEndsWith('fault 99 This is the last SMS of this day.', $this->told());
    }

    public function test_also_what_fails_has_an_end(): void
    {
        $this->ours->broken = true;
        for ($i = 0; $i < 300; $i++) {
            app(Alarm::class)->send("fault $i");
        }
        $this->assertSame(Alarm::TRIES_A_DAY, $this->ours->tried);
    }

    public function test_a_fault_that_comes_and_goes_does_not_use_up_the_alarms_of_others(): void
    {
        config(['poshora.watch.errors' => 1]);
        for ($i = 0; $i < 230; $i++) {
            $i % 23 === 0 && Log::error('again');
            $this->minute();
        }
        $this->assertCount(12, $this->ours->sent, 'six times, to two phones');
        for ($i = 0; $i < 6; $i++) {
            $this->minute('couriers');
        }
        $this->assertCount(14, $this->ours->sent);
        $this->assertStringContainsString('The queue couriers stands still', $this->told());
    }

    public function test_no_critical_message_hides_another(): void
    {
        Log::critical('The hourly limit for sign-in SMS is reached.');
        $this->minute();
        $this->assertCount(2, $this->ours->sent);
        Log::critical('The hourly limit for sign-in SMS is reached.');
        Log::critical('bKash does not accept our own keys, so no shop can pay its bill.');
        Log::critical('The hourly limit for sign-in SMS is reached.');
        $this->minute();
        $this->assertCount(4, $this->ours->sent);
        $this->assertStringContainsString('bKash does not accept our own keys', $this->ours->sent[2]['text']);
        $this->assertStringNotContainsString('hourly limit', $this->ours->sent[2]['text']);
    }

    public function test_a_long_list_still_fits_into_a_message_of_plain_letters(): void
    {
        app(Alarm::class)->send(str_repeat('শাড়ি and more. ', 80));
        $this->assertLessThanOrEqual(303, strlen($this->ours->sent[0]['text']));
        $this->assertSame(1, preg_match('/^[\x20-\x7e]+$/D', $this->ours->sent[0]['text']));
    }

    public function test_the_page_for_a_watcher_outside_says_no_when_the_clock_or_a_queue_stands_still(): void
    {
        $this->get('/up/work')->assertStatus(503);
        $this->minute();
        $this->get('/up/work')->assertOk()->assertSee('ok');
        for ($i = 0; $i < 5; $i++) {
            $this->minute('messages');
        }
        $this->get('/up/work')->assertStatus(503)->assertDontSee('messages');
        (new Beat('messages'))->handle();
        $this->get('/up/work')->assertOk();
        $this->travel(4)->minutes();
        $this->get('/up/work')->assertStatus(503);
    }

    public function test_the_health_page_says_no_without_the_memory_of_the_server(): void
    {
        $this->get('/up')->assertOk();
        Cache::shouldReceive('get')->andThrow(new RuntimeException('Connection refused'));
        $this->get('/up')->assertStatus(500);
    }

    public function test_the_watcher_outside_is_called_after_each_round(): void
    {
        config(['poshora.watch.beat' => 'https://watch.example/abc']);
        Http::fake(['watch.example/*' => Http::failedConnection()]);
        $this->minute();
        Http::assertSentCount(1);
    }

    public function test_the_clock_runs_the_watch_only_where_it_is_on(): void
    {
        $this->assertTrue(Watch::isOn());
        config(['poshora.watch.on' => false]);
        $this->assertFalse(Watch::isOn());
    }

    public function test_the_try_alarm_says_whether_it_went_out(): void
    {
        $this->assertSame(0, Artisan::call('watch:try'));
        $this->assertCount(2, $this->ours->sent);
        $this->ours->broken = true;
        $this->assertSame(1, Artisan::call('watch:try'));
    }

    public function test_the_command_lists_what_is_wrong_and_writes_nothing(): void
    {
        config(['poshora.watch.disk' => 0]);
        $this->assertSame(0, Artisan::call('watch:look'));
        $this->assertStringContainsString('% full', Artisan::output());
        $this->assertSame([0, 0], [DB::table('watch_faults')->count(), count($this->ours->sent)]);
    }

    public function test_a_new_queue_has_time_to_start(): void
    {
        Beats::send();
        $this->assertSame([], Beats::late());
    }

    /** @return \Closure(): list<string> */
    private function letters(): \Closure
    {
        $seen = [];
        Event::listen(MessageSent::class, function ($event) use (&$seen): void {
            $seen[] = (string) $event->message->getTextBody();
        });
        Mail::purge();

        return function () use (&$seen): array {
            return $seen;
        };
    }
}
