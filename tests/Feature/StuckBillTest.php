<?php

namespace Tests\Feature;

use App\Modules\Payments\Actions\SettleTry;
use App\Modules\Payments\Jobs\AskTry;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Payments\PayFailed;
use App\Modules\Watching\Fault;
use App\Modules\Watching\Look;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\PlanCase;

/** A payment of a plan that nobody could settle: who sees it, and what a person can do. */
class StuckBillTest extends PlanCase
{
    /** @var list<string> */
    protected array $connectionsToTransact = ['owner'];

    protected function rights(): void
    {
        config(['database.default' => 'owner', 'poshora.watch.disk' => 101]);
    }

    /** @return list<string> */
    private function seen(): array
    {
        return array_map(fn (Fault $one) => $one->name.($one->urgent ? '!' : ''), app(Look::class)->all());
    }

    /** Paid at bKash, but the answer got lost, and after that bKash was silent for more than a day. */
    private function silent(): PayTry
    {
        $try = $this->pay('khata', 1, 49900, 'late');
        $this->assertSame([], $this->seen(), 'the machine still asks');
        $this->assertSame(1, Artisan::call('bills:never', ['try' => (string) $try->id]));
        $this->travel(25)->hours();
        $this->enter();
        app(SettleTry::class)->trouble($try->id, new PayFailed('unsure'));
        $this->assertSame(['unsure', null], [$try->refresh()->state, $try->next_ask_at]);

        return $try;
    }

    public function test_it_is_seen_and_one_more_question_settles_it(): void
    {
        $try = $this->silent();
        $this->assertSame(['waits.bills'], $this->seen());
        Artisan::call('bills:look');
        $this->assertStringContainsString($try->invoice, Artisan::output());

        // The question itself is asked at once and not through the queue.
        Queue::fakeExcept([AskTry::class]);
        $this->assertSame(0, Artisan::call('bills:ask', ['try' => (string) $try->id]));
        $this->assertStringContainsString('and the bill is paid', Artisan::output());
        $this->enter();
        $this->assertSame('paid', $try->refresh()->state);
        $this->assertSame('paid', DB::table('bills')->where('id', $try->bill_id)->value('state'));
        $this->assertSame([], $this->seen());
        $this->assertSame([1, 1], [Artisan::call('bills:ask', ['try' => (string) $try->id]), Artisan::call('bills:never', ['try' => (string) $try->id])]);
    }

    public function test_a_person_says_that_it_never_came_and_the_shop_can_pay_again(): void
    {
        $try = $this->silent();
        $this->assertSame(0, Artisan::call('bills:never', ['try' => (string) $try->id]));
        $this->enter();
        $this->assertSame(['failed', 'person'], [$try->refresh()->state, $try->reason]);
        $this->assertSame([], $this->seen());
        $this->assertNull(DB::table('shop_plans')->where('shop_id', $this->shop->id)->first());
        $this->assertSame(1, Artisan::call('bills:never', ['try' => 'x']));
    }
}
