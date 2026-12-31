<?php

namespace Tests\Feature;

use App\Modules\Balance\Jobs\TellOfBalance;
use App\Modules\Balance\Wallet;
use App\Modules\Messages\Actions\SendNews;
use App\Modules\Messages\AutoNews;
use App\Modules\Messages\Enums\News;
use App\Modules\Messages\Jobs\TellBuyers;
use App\Modules\Messages\Models\SentMessage;
use App\Modules\Messages\OwnerSms;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Enums\Role;
use App\Support\Tenancy\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Page;
use Tests\PlanCase;

/** Messages that go by themselves, with the rights that the website has. */
final class AutoNewsTest extends PlanCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        ShopFront::mine()->update(['delivery_dhaka' => 0, 'delivery_outside' => 0]);
    }

    private function on(News ...$news): void
    {
        foreach ($news as $one) {
            AutoNews::turn($this->shop->id, $one, true);
        }
    }

    private function step(Order $order, OrderState $to): Order
    {
        $order->refresh();
        app(MoveOrder::class)($order->id, $to, $order->version);

        return $order->refresh();
    }

    /** @return array<string, list<int>> news => orders, at a moment that far from now */
    private function due(float $minutes): array
    {
        $rows = [];
        foreach (DB::select('select * from news_to_tell(500, ?)', [CarbonImmutable::createFromTimestamp(microtime(true))->addSeconds((int) ($minutes * 60))->toIso8601String()]) as $row) {
            $row = (array) $row;
            $rows[$row['news']][] = (int) $row['order_id'];
        }

        return $rows;
    }

    /** The first moment in the day time, so the test also works in the night. */
    private function morning(): float
    {
        $now = CarbonImmutable::createFromTimestamp(microtime(true), 'Asia/Dhaka');
        $soon = $now->addMinutes(3);

        return $soon->hour >= 8 && $soon->hour < 22 ? 3 : $now->diffInMinutes($soon->hour < 8 ? $soon->setTime(8, 5) : $soon->addDay()->setTime(8, 5));
    }

    /** What the clock and the worker do. */
    private function clock(): void
    {
        foreach ($this->due($this->morning()) as $news => $orders) {
            (new TellBuyers($this->shop->id, News::from($news), $orders))->handle(app(Tenant::class), app(SendNews::class));
        }
        $this->enter();
    }

    /** @return list<string> */
    private function told(): array
    {
        return array_values(SentMessage::query()->orderBy('id')->get()->map(fn (SentMessage $one) => "$one->order_id {$one->news->value}")->all());
    }

    public function test_nothing_goes_by_itself_until_the_shop_says_so(): void
    {
        $order = $this->step($this->written(), OrderState::Confirmed);
        $this->clock();
        $this->assertSame([[], 0], [$this->told(), DB::table('news_due')->count()]);

        // Only from then on, and only this kind.
        $this->on(News::Sent);
        $this->step($order, OrderState::Packed);
        $this->assertSame(0, DB::table('news_due')->count());
        $this->step($order, OrderState::Sent);
        $this->assertSame([], $this->due(1));
        $this->clock();
        $this->assertSame(["$order->id sent"], $this->told());
        $this->assertSame(0, DB::table('news_due')->count());
        $this->clock();
        $this->assertCount(1, $this->told());
    }

    public function test_an_order_that_goes_back_and_on_again_tells_once(): void
    {
        $this->on(News::Confirmed, News::Sent);
        $order = $this->step($this->written(), OrderState::Confirmed);
        $this->clock();
        // By hand as well: the same buyer does not hear it twice.
        $this->assertSame(0, app(SendNews::class)($this->shop, [$order->id], News::Confirmed)['started']);
        $this->step($order, OrderState::Cancelled);
        $this->step($order, OrderState::New);
        $this->step($order, OrderState::Confirmed);
        $this->clock();
        $this->assertSame(["$order->id confirmed"], $this->told());

        // A wrong tap that was put right within two minutes tells nobody.
        $other = $this->step($this->written(), OrderState::Confirmed);
        $this->step($other, OrderState::Cancelled);
        $this->clock();
        $this->assertSame(["$order->id confirmed"], $this->told());
        $this->assertSame(0, DB::table('news_due')->count());
    }

    public function test_nobody_is_woken_up_and_old_news_is_forgotten(): void
    {
        $this->on(News::Confirmed);
        $order = $this->step($this->written(), OrderState::Confirmed);
        $start = CarbonImmutable::createFromTimestamp(microtime(true), 'Asia/Dhaka');
        foreach (range(0, 22) as $hour) {
            $at = $hour * 60 + 3;
            $clock = $start->addMinutes($at)->hour;
            $this->assertSame($clock >= 8 && $clock < 22 ? ['confirmed' => [$order->id]] : [], $this->due($at), "at $clock");
        }
        $this->assertSame([], $this->due(24 * 60 + 5));
        $this->assertSame(0, DB::table('news_due')->count());
    }

    public function test_a_line_that_a_worker_dropped_comes_again(): void
    {
        $this->on(News::Confirmed);
        $order = $this->step($this->written(), OrderState::Confirmed);
        $at = $this->morning();
        $this->assertSame(['confirmed' => [$order->id]], $this->due($at));
        $this->assertSame([], $this->due($at + 1));
        $this->assertSame(1, DB::table('news_due')->count());
    }

    public function test_without_money_the_order_goes_on_and_says_so(): void
    {
        $this->on(News::Confirmed);
        $first = $this->step($this->written(), OrderState::Confirmed);
        $this->clock();
        $each = 1000 - Wallet::left();
        $orders = array_map(fn () => $this->step($this->written(), OrderState::Confirmed), range(1, intdiv(1000, $each) + 1));
        $this->clock();
        $this->assertCount(intdiv(1000, $each), $this->told());
        $this->assertLessThan($each, Wallet::left());
        $short = array_slice($orders, -2);
        foreach ($short as $order) {
            $this->assertSame(1, DB::table('order_events')->where('order_id', $order->id)->where('kind', 'sms_not_money')->count());
            $this->assertSame(OrderState::Packed, $this->step($order, OrderState::Packed)->state);
        }
        $this->assertSame(0, DB::table('order_events')->where('order_id', $first->id)->where('kind', 'like', 'sms_not_%')->count());
        // It does not try all day and write a line each time.
        $this->clock();
        $this->assertSame(2, DB::table('order_events')->where('kind', 'sms_not_money')->count());
    }

    public function test_a_number_is_asked_once_a_day_and_a_shop_asks_only_so_many(): void
    {
        config(['poshora.sms_limits.asks' => 2]);
        ShopFront::mine()->update(['phone' => '+8801712000001', 'show_phone' => true, 'delivery_dhaka' => 7000, 'delivery_outside' => 7000, 'advance_on' => true, 'advance_under' => 100, 'advance_after' => 1]);
        $this->on(News::Ask);
        $phone = fn (int $n) => tap($this->written(), fn (Order $order) => $order->update(['phone' => "+88017120009$n"]));
        // Each of them has sent something back before, so the shop wants money first.
        foreach ([10, 11, 12] as $n) {
            $old = $phone($n);
            foreach ([OrderState::Confirmed, OrderState::Packed, OrderState::Sent, OrderState::Returned] as $to) {
                $this->step($old, $to);
            }
        }
        DB::table('news_due')->delete();
        [$first, $same] = [$phone(10), $phone(10)];
        $this->clock();
        $this->assertSame(["$first->id ask"], $this->told());
        $later = $phone(10);
        $this->clock();
        $this->assertCount(1, $this->told());
        $why = fn (Order $order) => DB::table('order_events')->where('order_id', $order->id)->where('kind', 'like', 'sms_not_%')->pluck('kind')->all();
        $this->assertSame([['sms_not_again'], ['sms_not_again'], []], [$why($same), $why($later), $why($first)]);

        [$second, $third] = [$phone(11), $phone(12)];
        $this->clock();
        $this->assertSame(["$first->id ask", "$second->id ask"], $this->told());
        $this->assertSame(['sms_not_limit'], $why($third));
        // By hand it still goes: then a person has looked at it.
        app(SendNews::class)($this->shop, [$third->id], News::Ask);
        $this->assertCount(3, $this->told());
        $this->assertSame(0, DB::table('news_due')->count());
    }

    public function test_what_changed_meanwhile_counts(): void
    {
        $this->on(News::Confirmed, News::Ask);
        // Nothing has to be paid beforehand, so nobody is asked.
        $order = $this->written();
        $this->assertSame(1, DB::table('news_due')->where('news', 'ask')->count());
        $this->clock();
        $this->assertSame([[], 0], [$this->told(), DB::table('news_due')->count()]);

        $this->step($order, OrderState::Confirmed);
        AutoNews::turn($this->shop->id, News::Confirmed, false);
        $this->clock();
        $this->assertSame([[], 0], [$this->told(), DB::table('news_due')->count()]);

        $this->on(News::Confirmed);
        $this->step($this->written(), OrderState::Confirmed);
        $this->shop->update(['status' => 'closed']);
        $this->clock();
        $this->assertSame([], $this->told());
    }

    public function test_the_owner_switches_it_on(): void
    {
        $at = '/s/rongdhonu/sms/texts';
        $page = $this->actingAs($this->owner)->get($at)->assertInertia(fn (Page $page) => $page->where('auto', ['confirmed' => false, 'sent' => false, 'delivered' => false, 'ask' => false])->where('price', 50));
        $old = ['words' => $page->inertiaProps('words'), 'seen' => $page->inertiaProps('seen')];
        $all = ['confirmed' => true, 'sent' => false, 'delivered' => false, 'ask' => false];
        $this->post($at, $old)->assertSessionHasErrors('auto');
        $this->post($at, [...$old, 'auto' => [...$all, 'other' => true]])->assertSessionHasErrors('auto');
        $this->post($at, [...$old, 'auto' => [...$all, 'sent' => 'maybe']])->assertSessionHasErrors('auto.sent');
        $this->enter();
        $this->assertSame(0, DB::table('auto_news')->count());

        $this->post($at, [...$old, 'auto' => $all])->assertSessionHasNoErrors()->assertRedirect();
        $this->enter();
        $this->assertSame($all, AutoNews::all());
        $this->assertSame(1, DB::table('audit_entries')->where('action', 'messages.auto')->count());
        // Somebody else had the page open from before.
        $this->post($at, [...$old, 'auto' => $all])->assertSessionHasErrors('seen');
        $this->get('/s/rongdhonu/sms')->assertInertia(fn (Page $page) => $page->where('auto', true)->where('enough', 20));

        $packer = $this->person('+8801712000003', 'Mina');
        $this->seat($this->shop, $packer, Role::Packer);
        $this->actingAs($packer)->post($at, [...$old, 'auto' => $all])->assertForbidden();
    }

    public function test_the_owner_hears_once_that_little_is_left_and_once_that_nothing_is(): void
    {
        $tell = function (): void {
            foreach (DB::select('select * from wallets_to_tell()') as $row) {
                $row = (array) $row;
                foreach ([1, 2] as $ignored) {
                    (new TellOfBalance((int) $row['shop_id'], $row['how']))->handle(app(Tenant::class), app(OwnerSms::class));
                }
            }
            $this->enter();
        };
        $use = function (int $sum): void {
            $order = $this->step($this->written(), OrderState::Confirmed);
            DB::table('sent_messages')->insert(['shop_id' => $this->shop->id, 'order_id' => $order->id, 'news' => 'confirmed', 'phone' => 'x', 'text' => 'x', 'parts' => intdiv($sum, 50)]);
        };
        // With only what we gave, "little is left" would be the first thing a new shop hears.
        $use(500);
        $tell();
        $this->assertSame([], $this->sms->sent);
        $use(500);
        $tell();
        $tell();
        $this->assertCount(1, $this->sms->sent);
        $this->assertStringContainsString('rongdhonu', $this->sms->sent[0]['text']);
        $this->assertSame($this->owner->phone, $this->sms->sent[0]['phone']);
    }
}
