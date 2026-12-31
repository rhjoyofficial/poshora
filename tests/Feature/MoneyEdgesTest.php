<?php

namespace Tests\Feature;

use App\Modules\Balance\Wallet;
use App\Modules\Design\Jobs\WorkOnWish;
use App\Modules\Design\Wishes;
use App\Modules\Leaving\CloseShop;
use App\Modules\Messages\Actions\SendNews;
use App\Modules\Messages\Enums\News;
use App\Modules\Messages\Jobs\SendText;
use App\Modules\Messages\Models\SentMessage;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Payments\Actions\SettleTry;
use App\Modules\Payments\Contracts\PayDoor;
use App\Modules\Payments\Jobs\AskTry;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Shops\Models\Member;
use App\Modules\Writing\Writer;
use App\Modules\Writing\Written;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\PlanCase;

/** With the rights of the owner of the tables, so that time can be moved. */
final class MoneyEdgesTest extends PlanCase
{
    private const AT = '/s/rongdhonu/balance';

    /** @var list<string> */
    protected array $connectionsToTransact = ['owner'];

    protected function rights(): void
    {
        config(['database.default' => 'owner']);
    }

    private function open(int $amount): string
    {
        $answer = $this->actingAs($this->owner)->from(self::AT)->post(self::AT, ['key' => (string) Str::uuid(), 'amount' => $amount]);
        $this->enter();

        return (string) $answer->assertRedirectContains('/practice-pay/')->headers->get('Location');
    }

    private function finish(string $link, string $end = 'paid'): void
    {
        $back = (string) $this->post($link, ['end' => $end])->headers->get('Location');
        $this->get($back)->assertRedirect();
        $this->enter();
    }

    private function try_(): PayTry
    {
        return PayTry::query()->whereNotNull('bill_id')->orderByDesc('id')->firstOrFail();
    }

    private function gift(int $taka): void
    {
        DB::select("select move_money(?, 'gift', ?)", [$this->shop->id, $taka * 100]);
    }

    public function test_our_gift_is_named_as_own_money(): void
    {
        $this->finish($this->open(10000));
        // 10 start + 100 paid. 105 is used, so 5 of its own is left.
        DB::select("select move_money(?, 'held', ?, 'wish', 105, 100)", [$this->shop->id, -10500]);
        $this->assertSame(500, app(CloseShop::class)->open()['balance']);
        $this->gift(200);
        $this->assertSame(500, app(CloseShop::class)->open()['balance']);
    }

    public function test_own_money_stays_the_same_when_messages_are_forgotten(): void
    {
        $this->finish($this->open(10000));
        $message = $this->message();
        // Meanwhile the chat takes all that we gave.
        DB::select("select move_money(?, 'held', -1000, 'wish', 10, 100)", [$this->shop->id]);
        $message->become('sending');
        $message->become('failed');
        $sums = [Wallet::left(), Wallet::paidLeft()];
        SentMessage::query()->delete();
        $this->assertSame([10000, 10000, 10000, 10000], [...$sums, Wallet::left(), Wallet::paidLeft()]);
    }

    public function test_an_old_message_does_not_go_out_when_a_worker_wakes_up(): void
    {
        $message = $this->message();
        DB::table('sent_messages')->update(['created_at' => DB::raw("created_at - interval '16 minutes'")]);
        (new SendText($this->shop->id, $message->id))->handle(app(Tenant::class), $this->sms);
        $this->enter();
        $this->assertSame([[], 'failed', 1000], [$this->sms->sent, $message->refresh()->state, Wallet::left()]);
    }

    private function message(): SentMessage
    {
        $order = $this->written();
        app(MoveOrder::class)($order->id, OrderState::Confirmed, $order->version);
        app(SendNews::class)($this->shop, [$order->id], News::Confirmed);

        return SentMessage::query()->sole();
    }

    public function test_paid_after_the_shop_closed(): void
    {
        $this->finish($this->open(10000), 'late');
        $try = $this->try_();
        $this->assertSame('unsure', $try->state);
        $open = app(CloseShop::class)->open();
        app(CloseShop::class)->close($this->shop);
        (new AskTry($this->shop->id, $try->id))->handle(app(Tenant::class), app(PayDoor::class), app(SettleTry::class));
        $this->enter();
        $this->assertSame(11000, Wallet::left());
        $this->assertSame(10000, $open['paying'] + $open['balance'], 'money on its way to the balance is not named before closing');
    }

    public function test_a_closed_shop_does_not_pay_for_a_wish(): void
    {
        $member = Member::query()->where('user_id', $this->owner->id)->firstOrFail();
        $this->mock(Writer::class, fn ($w) => $w->allows(['isThere' => true, 'design' => new Written(['steps' => [['do' => 'words', 'headline' => 'Hello there']]], 1, 1)]));
        $turn = app(Wishes::class)->make($member, 'headline "Hello there"', null, 0);
        app(CloseShop::class)->close($this->shop);
        $this->app->call([new WorkOnWish($this->shop->id, $turn->id, $member->id), 'handle']);
        $this->enter();
        $this->assertSame(['failed', 0], [$turn->refresh()->state, $turn->used]);
    }
}
