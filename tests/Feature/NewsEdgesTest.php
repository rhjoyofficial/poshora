<?php

namespace Tests\Feature;

use App\Modules\Balance\Jobs\TellOfBalance;
use App\Modules\Balance\Wallet;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Leaving\CloseShop;
use App\Modules\Messages\Actions\SendNews;
use App\Modules\Messages\AutoNews;
use App\Modules\Messages\Enums\News;
use App\Modules\Messages\Jobs\SendText;
use App\Modules\Messages\Jobs\TellBuyers;
use App\Modules\Messages\Models\NoMessage;
use App\Modules\Messages\Models\SentMessage;
use App\Modules\Messages\OwnerSms;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Actions\SavePayAccount;
use App\Modules\Payments\Models\PayAccount;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Tenancy\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\PlanCase;

/** Messages that go by themselves, at the edges: what an independent check found. */
final class NewsEdgesTest extends PlanCase
{
    protected function setUp(): void
    {
        parent::setUp();
        ShopFront::mine()->update(['delivery_dhaka' => 0, 'delivery_outside' => 0]);
    }

    private function step(Order $order, OrderState ...$all): Order
    {
        foreach ($all as $to) {
            $order->refresh();
            app(MoveOrder::class)($order->id, $to, $order->version);
        }

        return $order->refresh();
    }

    /** The database hands out what is due, at a moment in the day time, and the worker runs. */
    private function clock(): void
    {
        $now = CarbonImmutable::createFromTimestamp(microtime(true), 'Asia/Dhaka')->addMinutes(3);
        $at = $now->hour >= 8 && $now->hour < 22 ? $now : ($now->hour < 8 ? $now->setTime(8, 5) : $now->addDay()->setTime(8, 5));
        $rows = [];
        foreach (DB::select('select * from news_to_tell(500, ?)', [$at->toIso8601String()]) as $row) {
            $rows[$row->news][] = (int) $row->order_id;
        }
        foreach ($rows as $news => $orders) {
            (new TellBuyers($this->shop->id, News::from($news), $orders))->handle(app(Tenant::class), app(SendNews::class));
        }
        $this->enter();
    }

    private function send(): void
    {
        foreach (SentMessage::query()->where('state', 'waiting')->pluck('id') as $id) {
            (new SendText($this->shop->id, $id))->handle(app(Tenant::class), $this->sms);
        }
        $this->enter();
    }

    private function tellOwner(): void
    {
        // Said by the clock, and by the job that found no money.
        $jobs = [...array_map(function (object $row) {
            ['shop_id' => $shop, 'how' => $how] = (array) $row;

            return new TellOfBalance((int) $shop, $how);
        }, DB::select('select * from wallets_to_tell()')), ...Queue::pushed(TellOfBalance::class)->all()];
        foreach ($jobs as $job) {
            $job->handle(app(Tenant::class), app(OwnerSms::class));
        }
        $this->enter();
    }

    private function on(News ...$news): void
    {
        foreach ($news as $one) {
            AutoNews::turn($this->shop->id, $one, true);
        }
    }

    public function test_unsure_goes_again_by_itself(): void
    {
        $this->on(News::Sent);
        $order = $this->step($this->written(), OrderState::Confirmed, OrderState::Packed, OrderState::Sent);
        $this->clock();
        $this->sms->broken = true; // took it, and was silent
        $this->send();
        $this->assertSame('unsure', SentMessage::query()->sole()->state);
        $this->sms->broken = false;
        // "Delivered" was a wrong tap, and is put right.
        $this->step($order, OrderState::Delivered, OrderState::Sent);
        $this->clock();
        $this->send();
        $this->assertSame(1, SentMessage::query()->count(), 'the same news was sent twice by itself');
    }

    public function test_owner_never_hears_that_it_is_empty(): void
    {
        $this->on(News::Confirmed, News::Sent);
        $first = $this->step($this->written(), OrderState::Confirmed);
        $this->clock();
        $this->step($first, OrderState::Packed, OrderState::Sent);
        $this->clock();
        AutoNews::turn($this->shop->id, News::Confirmed, false);
        foreach (range(1, 12) as $i) {
            $this->step($this->written(), OrderState::Confirmed, OrderState::Packed, OrderState::Sent);
            $this->clock();
        }
        $this->tellOwner();
        $this->tellOwner();
        $short = DB::table('order_events')->where('kind', 'sms_not_money')->count();
        $this->assertGreaterThan(0, $short);
        $this->assertCount(1, $this->sms->sent, 'SMS stopped for want of money and the owner was not told');
    }

    public function test_second_shop(): void
    {
        $this->on(News::Confirmed);
        $this->step($this->written(), OrderState::Confirmed);
        $this->clock();
        $first = $this->shop;
        $this->shop = $this->shop($this->owner, 'karim-store');
        $this->enter();
        $this->shop->update(['status' => 'live']);
        ShopFront::mine()->update(['delivery_dhaka' => 0, 'delivery_outside' => 0]);
        $this->saree = Variant::query()->create(['product_id' => Product::query()->create(['name' => 'Blue saree', 'status' => 'live'])->id, 'price' => 50000]);
        app(StockBook::class)->move($this->saree->id, Kind::Opening, 50);
        $this->on(News::Confirmed);
        $order = $this->step($this->written(), OrderState::Confirmed);
        $this->clock();
        $this->assertSame(1, DB::table('order_events')->where('order_id', $order->id)->where('kind', 'sms_not_money')->count());
        $this->tellOwner();
        $this->assertCount(1, $this->sms->sent, 'second shop: nothing goes, nobody hears it');
    }

    public function test_money_of_a_message_whose_order_was_deleted(): void
    {
        $this->on(News::Ask);
        ShopFront::mine()->update(['phone' => '+8801712000001', 'show_phone' => true, 'delivery_dhaka' => 7000, 'delivery_outside' => 7000, 'advance_on' => true, 'advance_under' => 100, 'advance_after' => 1]);
        $old = $this->step($this->written(), OrderState::Confirmed, OrderState::Packed, OrderState::Sent, OrderState::Returned);
        DB::table('news_due')->delete();
        $order = $this->written();
        $this->clock();
        $message = SentMessage::query()->sole();
        $this->assertSame('waiting', $message->state);
        $before = Wallet::left();
        $this->actingAs($this->owner)->from('/s/rongdhonu/bin')->post("/s/rongdhonu/bin/orders/$order->id", ['seen' => $order->refresh()->version, 'version' => $order->version])->assertSessionHasNoErrors()->assertRedirect();
        $this->delete("/s/rongdhonu/bin/orders/$order->id")->assertSessionHasNoErrors()->assertRedirect();
        $this->enter();
        $this->assertSame(0, SentMessage::query()->count());
        (new SendText($this->shop->id, $message->id))->handle(app(Tenant::class), $this->sms);
        $this->enter();
        DB::select('select give_up_messages()');
        $this->assertSame([], $this->sms->sent);
        $this->assertSame(1000, Wallet::left(), 'never sent and never given back');
    }

    public function test_ask_without_a_shown_phone_is_silent(): void
    {
        $this->on(News::Ask);
        ShopFront::mine()->update(['show_phone' => false, 'delivery_dhaka' => 7000, 'delivery_outside' => 7000, 'advance_on' => true, 'advance_under' => 100, 'advance_after' => 1]);
        $this->step($this->written(), OrderState::Confirmed, OrderState::Packed, OrderState::Sent, OrderState::Returned);
        DB::table('news_due')->delete();
        $order = $this->written();
        $this->assertSame(1, DB::table('news_due')->count());
        $this->clock();
        $kinds = DB::table('order_events')->where('order_id', $order->id)->pluck('kind')->all();
        $this->assertNotSame([], array_filter($kinds, fn ($k) => str_starts_with($k, 'sms_not')), 'nothing went and the order does not say so');
    }

    public function test_old_order_put_right_tells_the_buyer_it_was_sent(): void
    {
        $order = $this->step($this->written(), OrderState::Confirmed, OrderState::Packed, OrderState::Sent, OrderState::Delivered);
        $this->on(News::Sent);
        // The owner puts a wrong tap right; it was sent long before the switch was on.
        $this->step($order, OrderState::Sent);
        $this->clock();
        $this->assertSame(0, SentMessage::query()->count());
    }

    public function test_a_wrong_delivered_does_not_swallow_the_news_that_it_was_sent(): void
    {
        DB::table('auto_news')->insert(['shop_id' => $this->shop->id, 'news' => 'sent', 'created_at' => DB::raw("clock_timestamp() - interval '1 minute'")]);
        $order = $this->step($this->written(), OrderState::Confirmed, OrderState::Packed, OrderState::Sent, OrderState::Delivered);
        // The clock comes by while it stands wrongly on "delivered", and the line goes.
        $this->clock();
        $this->assertSame([0, 0], [SentMessage::query()->count(), DB::table('news_due')->count()]);
        $this->step($order, OrderState::Sent);
        $this->clock();
        $this->assertSame(News::Sent, SentMessage::query()->sole()->news);
    }

    public function test_an_ask_that_did_not_go_takes_no_place_of_the_day(): void
    {
        config(['poshora.sms_limits.asks' => 1]);
        $this->on(News::Ask);
        ShopFront::mine()->update(['phone' => '+8801712000001', 'show_phone' => true, 'delivery_dhaka' => 7000, 'delivery_outside' => 7000, 'advance_on' => true, 'advance_under' => 100, 'advance_after' => 1]);
        $this->step($this->written(), OrderState::Confirmed, OrderState::Packed, OrderState::Sent, OrderState::Returned);
        DB::table('news_due')->delete();
        foreach ([1, 2] as $many) {
            $this->written();
            $this->clock();
            $this->assertSame($many, SentMessage::query()->count());
            SentMessage::query()->where('state', 'waiting')->sole()->become($many === 1 ? 'failed' : 'sending');
        }
        $this->written();
        $this->clock();
        $this->assertSame(2, SentMessage::query()->count(), 'one is on its way, and that is all for the day');
    }

    public function test_a_refused_ask_counts_as_asked(): void
    {
        $this->on(News::Ask);
        ShopFront::mine()->update(['phone' => '+8801712000001', 'show_phone' => true, 'delivery_dhaka' => 7000, 'delivery_outside' => 7000, 'advance_on' => true, 'advance_under' => 100, 'advance_after' => 1]);
        $this->step($this->written(), OrderState::Confirmed, OrderState::Packed, OrderState::Sent, OrderState::Returned);
        DB::table('news_due')->delete();
        $this->written();
        $this->clock();
        SentMessage::query()->sole()->become('sending');
        SentMessage::query()->sole()->become('failed');
        $two = $this->written();
        $this->clock();
        $this->assertSame(2, SentMessage::query()->count());
    }

    public function test_money_taken_by_the_chat_in_the_same_moment(): void
    {
        $orders = array_map(fn () => $this->step($this->written(), OrderState::Confirmed), range(1, 5));
        $turn = DB::table('design_turns')->insertGetId(['shop_id' => $this->shop->id, 'user_id' => $this->owner->id, 'by_name' => 'S', 'way' => 'chat', 'said' => 'x', 'state' => 'waiting', 'base' => 'x']);
        $done = false;
        // Between the look at the pot and the third message a wish takes nearly all of it.
        SentMessage::creating(function () use (&$done, $turn): void {
            if (! $done) {
                $done = true;
                DB::select('select pay_for_wish(?, 9)', [$turn]);
            }
        });
        $answer = $this->actingAs($this->owner)->from('/s/rongdhonu/sms')->post('/s/rongdhonu/sms', ['news' => 'confirmed', 'orders' => array_map(fn ($o) => $o->id, $orders)]);
        SentMessage::flushEventListeners();
        $this->assertNotSame(500, $answer->getStatusCode());
        $this->enter();
        $this->assertSame(5, SentMessage::query()->count(), 'the second look finds what is left');
    }

    public function test_worker_that_comes_late_after_the_clock_gave_up(): void
    {
        $order = $this->step($this->written(), OrderState::Confirmed);
        app(SendNews::class)($this->shop, [$order->id], News::Confirmed);
        $m = SentMessage::query()->sole();
        DB::table('sent_messages')->update(['state' => 'failed']);
        $this->assertSame(1000, Wallet::left());
        (new SendText($this->shop->id, $m->id))->handle(app(Tenant::class), $this->sms);
        $this->enter();
        $this->assertSame([], $this->sms->sent);
        $this->assertSame(1000, Wallet::left());
    }

    public function test_closed_shop_gets_its_money_back(): void
    {
        $order = $this->step($this->written(), OrderState::Confirmed);
        app(SendNews::class)($this->shop, [$order->id], News::Confirmed);
        $this->assertLessThan(1000, Wallet::left());
        app(CloseShop::class)->close($this->shop);
        $this->send();
        $this->assertSame([], $this->sms->sent);
        $this->assertSame(1000, Wallet::left());
    }

    public function test_who_said_stop_hears_nothing(): void
    {
        $this->on(News::Confirmed);
        $order = $this->step($this->written(), OrderState::Confirmed);
        $this->clock();
        NoMessage::stop($order->phone, 'buyer');
        $this->send();
        $this->step($this->written(), OrderState::Confirmed);
        $this->clock();
        $this->send();
        $this->assertSame([], $this->sms->sent);
        $this->assertSame(1000, Wallet::left());
    }

    public function test_a_worker_that_starts_again_in_the_night(): void
    {
        $this->on(News::Confirmed);
        $order = $this->step($this->written(), OrderState::Confirmed);
        // Given out by the database at 9:50 PM. The worker stood still and starts again at 3 AM.
        $at = CarbonImmutable::createFromTimestamp(microtime(true), 'Asia/Dhaka')->addMinutes(5);
        $at = $at->setTime(21, 50)->lt($at) ? $at->addDay()->setTime(21, 50) : $at->setTime(21, 50);
        $row = DB::selectOne('select * from news_to_tell(500, ?)', [$at->toIso8601String()]);
        $job = unserialize(serialize(new TellBuyers((int) $row->shop_id, News::from($row->news), [(int) $row->order_id])));
        Carbon::setTestNow(Carbon::parse('2027-03-22 03:00', 'Asia/Dhaka'));
        $job->handle(app(Tenant::class), app(SendNews::class));
        $this->enter();
        $this->send();
        $this->assertSame([], $this->sms->sent);
    }

    public function test_asked_again_while_the_payment_has_no_answer_yet(): void
    {
        $this->on(News::Ask);
        ShopFront::mine()->update(['phone' => '+8801712000001', 'show_phone' => true, 'delivery_dhaka' => 7000, 'delivery_outside' => 7000, 'advance_on' => true, 'advance_under' => 100, 'advance_after' => 1]);
        $this->step($this->written(), OrderState::Confirmed, OrderState::Packed, OrderState::Sent, OrderState::Returned);
        DB::table('news_due')->delete();
        $order = $this->written();
        app(SavePayAccount::class)->keys(['username' => 'shop', 'password' => 'pw-1234', 'app_key' => 'key-1234', 'app_secret' => 'secret-1234']);
        $account = PayAccount::query()->sole();
        $try = PayTry::query()->create(['order_id' => $order->id, 'account_id' => $account->id, 'amount' => 7000, 'once_key' => (string) Str::uuid(), 'invoice' => 'P'.strtoupper(Str::random(24))]);
        $try->update(['payment_id' => 'PR1', 'link' => '/x']);
        $try->update(['state' => 'paying', 'tried_at' => now(), 'next_ask_at' => now()->addMinute()]);
        $try->update(['state' => 'unsure']);
        $this->clock();
        $this->assertSame(0, SentMessage::query()->where('order_id', $order->id)->count(), 'asked for money that may be paid already');
    }
}
