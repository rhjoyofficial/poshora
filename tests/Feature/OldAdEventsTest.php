<?php

namespace Tests\Feature;

use App\Modules\Ads\Models\AdAccount;
use App\Modules\Ads\Models\AdEvent;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Actions\WriteOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\StaffOrder;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Tenancy\Tenant;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * What happens with time to orders an ad account has not heard about. The website may not
 * change when they were written, so this test works with the rights of the owner of the tables.
 */
final class OldAdEventsTest extends TestCase
{
    /** @var list<string> */
    protected array $connectionsToTransact = ['owner'];

    public function createApplication(): Application
    {
        $app = parent::createApplication();
        $app['config']->set('database.default', 'owner');

        return $app;
    }

    public function test_an_old_order_is_not_counted_late_and_is_forgotten(): void
    {
        $shop = $this->shop($this->person());
        $tenant = app(Tenant::class);
        $tenant->run($shop, function (): void {
            ShopFront::mine()->update(['delivery_dhaka' => 0, 'delivery_outside' => 0]);
            $product = Product::query()->create(['name' => 'Sari', 'status' => 'live']);
            $sari = Variant::query()->create(['product_id' => $product->id, 'price' => 100]);
            app(StockBook::class)->move($sari->id, Kind::Opening, 5);
            AdAccount::query()->create(['place' => 'meta', 'code' => '1234567890123456', 'secret' => 'a-key', 'key_end' => 'key1']);
            foreach ([false, true] as $wait) {
                $order = app(WriteOrder::class)->take(new StaffOrder(new Buyer('Rina', '+8801712000008', 'House 14, Road 3', 'dhaka'), Basket::of([$sari->id => 1]), null, 0, 100), 'hand', (string) Str::uuid());
                AdEvent::query()->create(['order_id' => $order->id, 'place' => 'meta', 'wait_confirm' => $wait, 'visit' => ['agent' => 'Phone 1.0']]);
            }
            $this->assertSame(2, Order::query()->count());
        });
        $after = function (string $age) use ($shop, $tenant): array {
            DB::statement("update ad_events set created_at = now() - interval '$age' where shop_id = $shop->id");
            DB::statement('select forget_ad_events()');

            return $tenant->run($shop, fn () => AdEvent::query()->orderBy('wait_confirm')->get()->map(fn (AdEvent $event) => [$event->state, $event->visit !== null])->all());
        };

        $this->assertSame([['waiting', true], ['waiting', true]], $after('23 hours'));
        $this->assertSame([['late', false], ['waiting', true]], $after('25 hours'));
        $this->assertSame([['late', false], ['waiting', true]], $after('6 days 19 hours'));
        $this->assertSame([['late', false], ['late', false]], $after('6 days 21 hours'));
        $this->assertSame([], DB::select('select * from ad_events_due(500)'), 'A late one is never told.');
        $this->assertCount(2, $after('89 days'));
        $this->assertSame([], $after('91 days'));
    }
}
