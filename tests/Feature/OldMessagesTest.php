<?php

namespace Tests\Feature;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Messages\Actions\SendNews;
use App\Modules\Messages\Enums\News;
use App\Modules\Messages\Jobs\SendText;
use App\Modules\Messages\Models\NoMessage;
use App\Modules\Messages\Models\SentMessage;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Actions\WriteOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\StaffOrder;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Tenancy\Tenant;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * What happens to messages with time. The website may not change when a message was
 * written, so this test works with the rights of the owner of the tables.
 */
final class OldMessagesTest extends TestCase
{
    /** @var list<string> */
    protected array $connectionsToTransact = ['owner'];

    public function createApplication(): Application
    {
        $app = parent::createApplication();
        $app['config']->set('database.default', 'owner');

        return $app;
    }

    public function test_news_that_waited_too_long_does_not_go_by_surprise(): void
    {
        Queue::fake();
        $shop = $this->shop($this->person());
        $tenant = app(Tenant::class);
        $states = fn () => $tenant->run($shop, fn () => SentMessage::query()->pluck('state')->all());
        $tenant->run($shop, function () use ($shop): void {
            $shop->update(['status' => 'live']);
            ShopFront::mine()->update(['delivery_dhaka' => 0, 'delivery_outside' => 0]);
            $product = Product::query()->create(['name' => 'Sari', 'status' => 'live']);
            $sari = Variant::query()->create(['product_id' => $product->id, 'price' => 100]);
            app(StockBook::class)->move($sari->id, Kind::Opening, 5);
            $order = app(WriteOrder::class)->take(new StaffOrder(new Buyer('Rina', '+8801712000008', 'House 14, Road 3', 'dhaka'), Basket::of([$sari->id => 1]), null, 0, 100), 'hand', (string) Str::uuid());
            app(MoveOrder::class)($order->id, OrderState::Confirmed, $order->version);
            $this->assertSame(1, app(SendNews::class)($shop, [$order->id], News::Confirmed)['started']);
        });

        DB::statement('select give_up_messages()');
        $this->assertSame(['waiting'], $states());

        DB::statement("update sent_messages set created_at = now() - interval '16 minutes' where shop_id = $shop->id");
        DB::statement('select give_up_messages()');
        $this->assertSame(['failed'], $states());
        foreach (Queue::pushed(SendText::class) as $job) {
            $job->handle(app(Tenant::class), $this->sms);
        }
        $this->assertSame([], $this->sms->sent);

        // A worker that died in the middle may have sent it.
        DB::statement("update sent_messages set state = 'sending' where shop_id = $shop->id");
        DB::statement('select give_up_messages()');
        $this->assertSame(['unsure'], $states());

        // A buyer's "no" can be taken back at once, not by whoever finds the address a day later.
        $tenant->run($shop, function (): void {
            NoMessage::stop('+8801712000008', 'buyer');
            $this->assertTrue(NoMessage::justSaid('+8801712000008')->exists());
            DB::statement("update no_messages set created_at = now() - interval '61 minutes' where phone = '+8801712000008'");
            $this->assertFalse(NoMessage::justSaid('+8801712000008')->exists());
        });

        DB::statement("update sent_messages set created_at = now() - interval '89 days' where shop_id = $shop->id");
        DB::statement('select forget_messages()');
        $this->assertCount(1, $states());
        DB::statement("update sent_messages set created_at = now() - interval '91 days' where shop_id = $shop->id");
        DB::statement('select forget_messages()');
        $this->assertSame([], $states());
    }
}
