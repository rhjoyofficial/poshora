<?php

namespace Tests\Feature;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Messages\OwnerSms;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Plans\Jobs\WarnOfPlan;
use App\Modules\Plans\Room;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Actions\CreateShop;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Page;
use Tests\PlanCase;

/** One person, several shops: going from one to the other, and free orders that are for the person. */
final class SeveralShopsTest extends PlanCase
{
    /** @var list<string> */
    protected array $connectionsToTransact = ['owner'];

    private Shop $first;

    private Shop $second;

    protected function rights(): void
    {
        config(['database.default' => 'owner']);
        DB::statement("update plans set orders = case code when 'start' then 3 when 'khata' then 6 when 'karbar' then 9 end");
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->first = $this->shop;
        app(Tenant::class)->forget();
        app(Tenant::class)->actAs($this->owner->id);
        $this->second = app(CreateShop::class)($this->owner, 'Mati Ghor', 'matighor');
        $this->shop = $this->second;
        $this->enter();
        $this->second->update(['status' => 'live']);
        ShopFront::mine()->update(['delivery_dhaka' => 7000, 'delivery_outside' => 13000]);
        $cup = Variant::query()->create(['product_id' => Product::query()->create(['name' => 'Clay cup', 'status' => 'live'])->id, 'price' => 50000]);
        app(StockBook::class)->move($cup->id, Kind::Opening, 50);
        $this->to($this->first);
    }

    private function to(Shop $shop): void
    {
        $this->shop = $shop;
        $this->enter();
        $this->saree = Variant::query()->firstOrFail();
    }

    private function inTheSecond(int $many, string $day): void
    {
        $this->to($this->second);
        $this->orders($many, $day);
        $this->to($this->first);
    }

    /** @return array{string, int, int} */
    private function room(Shop $shop): array
    {
        $this->to($shop);
        $room = Room::now();

        return [$room->state(), $room->used, $room->shops];
    }

    private function warn(Shop ...$shops): int
    {
        $before = count($this->sms->sent);
        foreach ($shops as $shop) {
            (new WarnOfPlan($shop->id))->handle(app(Tenant::class), app(OwnerSms::class));
        }

        return count($this->sms->sent) - $before;
    }

    public function test_free_orders_are_for_the_person_and_a_paid_plan_is_for_the_shop(): void
    {
        $this->inTheSecond(2, '2027-03-15');
        $this->orders(2, '2027-03-16');
        $this->assertSame(['over', 4, 2], $this->room($this->first));
        $this->assertSame(['over', 4, 2], $this->room($this->second));
        $this->assertSame('2027-03-23', Room::now()->stopsAt()?->setTimezone('Asia/Dhaka')->format('Y-m-d'));

        // One pays: both count alone, and both go on.
        $this->to($this->first);
        $this->has('khata', '2027-04-19', '2027-03-20');
        $this->assertSame([['fine', 2, 1], ['fine', 2, 1]], array_map($this->room(...), [$this->first, $this->second]));

        // The shop of somebody else never counts, also when the owner works there.
        $other = $this->person('+8801819336299');
        $theirs = $this->shop($other, 'theirs');
        $this->seat($theirs, $this->owner, Role::Manager);
        $this->assertSame(['fine', 2, 1], $this->room($this->second));
        app(Tenant::class)->run($theirs, fn () => $this->assertSame([0, 1], [Room::now()->used, Room::now()->shops]));
    }

    public function test_the_owner_hears_it_once_for_all_shops_and_all_of_them_stop_after_the_same_week(): void
    {
        $this->inTheSecond(2, '2027-03-19');
        $this->orders(2, '2027-03-19');
        $ids = array_column(DB::select('select shops_to_warn() as id'), 'id');
        $this->assertEqualsCanonicalizing([$this->first->id, $this->second->id], $ids);
        $this->assertSame(1, $this->warn($this->first, $this->second, $this->first));
        $this->assertStringContainsString(__('sms.plan_over_all', ['used' => 4, 'most' => 3, 'day' => '26/3'], 'bn'), $this->sms->sent[count($this->sms->sent) - 1]['text']);

        // The same trick as with one shop: cancel, open again. It wins no second week in any of them.
        $this->to($this->first);
        Carbon::setTestNow('2027-03-25 12:00:00');
        $order = Order::query()->orderBy('id')->firstOrFail();
        app(MoveOrder::class)($order->id, OrderState::Cancelled, $order->version);
        $this->assertSame('near', $this->room($this->second)[0]);
        $this->to($this->first);
        app(MoveOrder::class)($order->id, OrderState::New, $order->refresh()->version);
        DB::table('orders')->where('id', $order->id)->update(['counts_from' => now()]);
        Carbon::setTestNow('2027-03-27 13:00:00');
        foreach ([$this->second, $this->first] as $shop) {
            $this->assertSame('stopped', $this->room($shop)[0]);
        }
        $this->assertSame('closed', $this->refusal($this->fromThePage(...)));
        $this->assertSame(1, $this->warn($this->second, $this->first));
    }

    public function test_a_shop_whose_paid_time_is_over_brings_its_orders_and_a_week(): void
    {
        $this->inTheSecond(2, '2027-03-02');
        $this->to($this->first);
        $this->orders(3, '2027-03-03');
        $this->has('khata', '2027-03-18', '2027-02-19');
        foreach ([$this->first, $this->second] as $shop) {
            $this->assertSame(['over', 5, 2], $this->room($shop));
            $this->assertSame('2027-03-26', Room::now()->stopsAt()?->setTimezone('Asia/Dhaka')->format('Y-m-d'));
        }
    }

    public function test_the_page_names_the_shops_that_count_together_and_only_the_owner_sees_it(): void
    {
        $this->orders(4, '2027-03-19');
        $this->actingAs($this->owner)->get('/s/rongdhonu/plan')->assertOk()->assertInertia(fn (Page $page) => $page->has('together', 2)->where('together.0', 'Mati Ghor')->where('plan.shops', 2));
        $this->enter();
        $manager = $this->person('+8801819336298');
        $this->seat($this->first, $manager, Role::Manager);
        $this->actingAs($manager)->get('/s/rongdhonu')->assertOk()->assertInertia(fn (Page $page) => $page->where('plan.shops', 1)->where('plan.used', null)->has('shops', 1));
    }

    public function test_the_menu_has_all_shops_of_the_person_and_no_other(): void
    {
        $this->shop($this->person('+8801819336299'), 'theirs');
        app(Tenant::class)->forget();
        $this->actingAs($this->owner)->get('/s/rongdhonu')->assertOk()->assertInertia(fn (Page $page) => $page->has('shops', 2)
            ->where('shops.0', ['name' => 'Mati Ghor', 'slug' => 'matighor', 'status' => 'live']));
        $this->actingAs($this->owner)->get('/s/theirs')->assertNotFound();

        // The list opens by itself with several shops, and on request with one.
        $this->actingAs($this->owner)->get('/shops')->assertInertia(fn (Page $page) => $page->component('shops/choose')->has('shops', 2));
        $one = $this->person('+8801819336297');
        $this->shop($one, 'single');
        app(Tenant::class)->forget();
        $this->actingAs($one)->get('/shops')->assertRedirect('/s/single');
        $this->actingAs($one)->get('/shops?all=1')->assertInertia(fn (Page $page) => $page->component('shops/choose')->has('shops', 1));
    }
}
