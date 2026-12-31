<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Balance\Wallet;
use App\Modules\Leaving\CloseShop;
use App\Modules\Messages\Actions\SendNews;
use App\Modules\Messages\Enums\News;
use App\Modules\Messages\Jobs\SendText;
use App\Modules\Messages\Models\SentMessage;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Actions\SettleTry;
use App\Modules\Payments\Contracts\PayDoor;
use App\Modules\Payments\Jobs\AskTry;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Plans\Models\Bill;
use App\Modules\Shops\Enums\Role;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Page;
use Symfony\Component\HttpFoundation\Response;
use Tests\PlanCase;

/** Money beforehand, with the rights that the website has. */
final class BalanceTest extends PlanCase
{
    private const AT = '/s/rongdhonu/balance';

    /** @return TestResponse<Response> */
    private function add(int $amount, ?string $key = null, ?User $who = null): TestResponse
    {
        $answer = $this->actingAs($who ?? $this->owner)->from(self::AT)->post(self::AT, ['key' => $key ?? (string) Str::uuid(), 'amount' => $amount]);
        $this->enter();

        return $answer;
    }

    private function paid(int $amount, string $end = 'paid'): PayTry
    {
        $link = (string) $this->add($amount)->assertRedirectContains('/practice-pay/')->headers->get('Location');
        $this->get($link)->assertInertia(fn (Page $page) => $page->where('amount', $amount));
        $back = (string) $this->post($link, ['end' => $end])->headers->get('Location');
        $this->get($back)->assertRedirect(self::AT);
        $this->enter();

        return PayTry::query()->whereNotNull('bill_id')->orderByDesc('id')->firstOrFail();
    }

    private function confirmed(): Order
    {
        $order = $this->written();
        app(MoveOrder::class)($order->id, OrderState::Confirmed, $order->version);

        return $order->refresh();
    }

    /** @return array{started: int, parts: int, not: array<int, string>} */
    private function tell(Order ...$orders): array
    {
        return app(SendNews::class)($this->shop, array_values(array_map(fn (Order $order) => $order->id, $orders)), News::Confirmed);
    }

    private function send(): void
    {
        foreach (SentMessage::query()->where('state', 'waiting')->pluck('id') as $id) {
            (new SendText($this->shop->id, $id))->handle(app(Tenant::class), $this->sms);
        }
        $this->enter();
    }

    /** What the list says must be what the pot says, line by line. */
    private function adds(int $left): void
    {
        $moves = DB::table('wallet_moves')->orderBy('id')->get();
        $sum = 0;
        foreach ($moves as $move) {
            $sum += $move->amount;
            $this->assertSame($sum, $move->left_after);
        }
        $this->assertSame([$left, $left], [Wallet::left(), $moves->isEmpty() ? $left : $sum]);
    }

    public function test_money_that_is_paid_in_is_there_once_and_has_a_bill(): void
    {
        $this->adds(1000);
        $try = $this->paid(30000);
        $this->adds(31000);
        // The bank of the buyer says it again: a reload, the clock, two tabs.
        DB::select('select settle_bill(?)', [$try->id]);
        (new AskTry($this->shop->id, $try->id))->handle(app(Tenant::class), app(PayDoor::class), app(SettleTry::class));
        $this->enter();
        $this->adds(31000);

        $bill = Bill::query()->sole();
        $this->assertSame(['balance', null, 30000, 'paid', null, null], [$bill->what, $bill->plan, $bill->amount, $bill->state, $bill->from_day, $bill->until_day]);
        $this->assertStringEndsWith('-00001', (string) $bill->number);
        // It buys no days of a plan, and the next bill of a plan takes the next number.
        $this->assertSame(0, DB::table('shop_plans')->count());
        $this->pay('khata', 1, 49900);
        $this->assertStringEndsWith('-00002', (string) Bill::query()->orderByDesc('id')->value('number'));

        $this->get(self::AT)->assertOk()->assertInertia(fn (Page $page) => $page->component('balance/index')->where('left', 31000)->where('sms', 620)->where('ready', true)->where('open', null)
            ->has('moves', 2)->where('moves.0.kind', 'paid_in')->where('moves.0.bill', $bill->id)->where('moves.0.left_after', 31000)->where('moves.1.kind', 'start'));
        $this->get('/s/rongdhonu/plan')->assertInertia(fn (Page $page) => $page->has('bills', 1)->where('bills.0.plan', 'khata'));
        $this->get("/s/rongdhonu/plan/bills/$bill->id")->assertOk()->assertInertia(fn (Page $page) => $page->where('bill.what', 'balance')->where('bill.amount', 30000)->where('bill.from', null));
    }

    public function test_what_does_not_fit_is_not_begun(): void
    {
        $manager = $this->person('+8801712000003', 'Mina');
        $this->seat($this->shop, $manager, Role::Manager);
        $this->add(10000, who: $manager)->assertForbidden();
        $this->actingAs($manager)->get(self::AT)->assertForbidden();
        $this->enter();
        foreach ([0, -10000, 9999, 100, 20000] as $wrong) {
            $this->add($wrong)->assertSessionHasErrors('amount');
        }
        $this->assertSame(0, Bill::query()->count());

        // Only a few tries a minute.
        Carbon::setTestNow('2027-03-20 12:05:00');
        // The same press twice is one bill. The same key for something else is refused.
        $key = (string) Str::uuid();
        $this->add(10000, $key)->assertRedirectContains('/practice-pay/');
        $this->add(10000, $key);
        $this->assertSame(1, Bill::query()->count());
        $this->add(30000, $key)->assertSessionHasErrors('amount');
        $this->choose('khata', 1, 49900, $key)->assertSessionHasErrors('plan');
        $this->assertSame([1, 1000], [Bill::query()->count(), Wallet::left()]);

        // Without an answer nothing is added, and nobody pays twice.
        $this->paid(10000, 'late');
        $this->add(10000)->assertSessionHasErrors(['amount' => __('plans.refused.open')]);
        $this->adds(1000);
        $this->get(self::AT)->assertInertia(fn (Page $page) => $page->where('open.amount', 10000));
    }

    public function test_an_sms_takes_its_money_and_brings_it_back_when_it_did_not_go(): void
    {
        [$one, $two, $three] = [$this->confirmed(), $this->confirmed(), $this->confirmed()];
        $told = $this->tell($one);
        $parts = $told['parts'];
        $this->assertGreaterThan(0, $parts);
        $this->adds(1000 - 50 * $parts);
        $this->send();
        $this->adds(1000 - 50 * $parts);
        $this->assertSame('sent', SentMessage::query()->value('state'));

        // No answer: it may have gone, so it stays paid.
        $this->tell($two);
        $this->sms->broken = true;
        $this->send();
        $this->assertSame('unsure', SentMessage::query()->orderByDesc('id')->value('state'));
        $this->adds(1000 - 100 * $parts);

        // A clear no. It comes back at the price it was taken for, once.
        $this->tell($three);
        $this->adds(1000 - 150 * $parts);
        $last = SentMessage::query()->orderByDesc('id')->firstOrFail();
        $last->become('sending');
        $last->become('failed');
        $last->become('failed');
        $this->adds(1000 - 100 * $parts);
        $last->become('sending');
        $last->become('stopped');
        $this->adds(1000 - 100 * $parts);

        $this->actingAs($this->owner)->get(self::AT)->assertInertia(fn (Page $page) => $page->where('moves.0.kind', 'back')->where('moves.0.what', 'sms')->where('moves.0.order', $three->id)->where('moves.1.kind', 'held')->where('moves.1.units', $parts));
    }

    public function test_an_empty_pot_stops_the_sms_and_never_the_order(): void
    {
        $parts = $this->tell($this->confirmed())['parts'];
        $many = intdiv(1000 - 50 * $parts, 50 * $parts);
        $orders = array_map(fn () => $this->confirmed(), range(1, $many + 2));
        $told = $this->tell(...$orders);
        $this->assertSame([$many, ['money', 'money']], [$told['started'], array_values($told['not'])]);
        $this->assertLessThan(50 * $parts, Wallet::left());
        $this->adds(1000 - 50 * $parts * ($many + 1));
        // The order goes on without it.
        $order = $orders[$many];
        app(MoveOrder::class)($order->id, OrderState::Packed, $order->version);
        $this->assertSame(OrderState::Packed, $order->refresh()->state);

        $this->paid(10000);
        $this->assertSame(1, $this->tell($orders[$many + 1])['started']);
    }

    public function test_only_the_first_shop_of_an_owner_gets_something_to_try(): void
    {
        $this->tell($this->confirmed());
        $second = $this->shop($this->owner, 'karim-store');
        $left = app(Tenant::class)->run($second, fn () => Wallet::left());
        $this->enter();
        $this->assertSame(0, $left);
        $this->assertSame(1, DB::table('wallet_moves')->where('kind', 'start')->count());
    }

    public function test_the_website_can_make_no_money(): void
    {
        $this->paid(10000);
        $id = $this->shop->id;
        $refused = [
            'move' => fn () => DB::table('wallet_moves')->insert(['shop_id' => $id, 'kind' => 'gift', 'amount' => 5, 'left_after' => 5]),
            'pot' => fn () => DB::table('wallets')->update(['balance' => 1]),
            'by the function' => fn () => DB::select("select move_money(?, 'gift', 5)", [$id]),
            'back' => fn () => DB::select('select pay_back(?, 1)', [$id]),
            'price' => fn () => DB::table('use_prices')->update(['price' => 0]),
            'choice' => fn () => DB::table('top_up_choices')->insert(['amount' => 1, 'bonus' => 999999]),
            'history' => fn () => DB::table('wallet_moves')->delete(),
        ];
        foreach ($refused as $name => $work) {
            $this->assertSame('42501', $this->code($work), $name);
        }
        // A bill of an amount that nobody offers, and one with a number of its own.
        $bill = fn (array $more) => fn () => DB::table('bills')->insert(['shop_id' => $id, 'once_key' => Str::uuid(), 'what' => 'balance', 'months' => 1, 'price' => 1, 'amount' => 1, 'state' => 'open', ...$more]);
        $this->assertNotSame('', $this->code($bill([])));
        $this->assertSame('', $this->code($bill(['price' => 10000, 'number' => 'P-2027-00002', 'carried' => 500])));
        $row = DB::table('bills')->orderByDesc('id')->first();
        $this->assertSame([null, 0, 10000], [$row?->number, $row?->carried, $row?->amount]);
        $this->adds(11000);
    }

    public function test_the_list_adds_up_after_everything_that_can_happen(): void
    {
        $orders = array_map(fn () => $this->confirmed(), range(1, 12));
        mt_srand(17);
        foreach ($orders as $at => $order) {
            $at % 5 === 4 && $this->paid(10000);
            $this->tell($order);
            $message = SentMessage::query()->orderByDesc('id')->first();
            $message === null ?: $message->become(['sent', 'failed', 'stopped', 'unsure'][mt_rand(0, 3)]);
        }
        $paid = DB::table('wallet_moves')->where('kind', 'paid_in')->sum('amount');
        $used = 50 * (int) SentMessage::query()->whereNotIn('state', SentMessage::FREE)->sum('parts');
        $this->adds(1000 + (int) $paid - $used);
        // Before the shop is closed its own money is named, and not what we gave.
        $this->assertSame(min((int) $paid, Wallet::left()), app(CloseShop::class)->open()['balance']);
    }

    public function test_the_wallet_of_another_shop_is_out_of_reach(): void
    {
        $this->paid(10000);
        $bill = Bill::query()->sole();
        $karim = $this->person('+8801712000051', 'Karim');
        $this->shop($karim, 'karim-store');
        $this->actingAs($karim)->get(self::AT)->assertNotFound();
        $this->actingAs($karim)->get("/s/karim-store/plan/bills/$bill->id")->assertNotFound();
        $this->actingAs($karim)->get('/s/karim-store/balance')->assertInertia(fn (Page $page) => $page->where('left', 1000)->where('moves', []));
    }
}
