<?php

namespace Tests\Feature;

use App\Modules\Orders\Models\Order;
use App\Modules\Woo\Models\WooOrder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\PlanCase;
use Tests\WooThere;

/** Runs as the owner of the tables, because only that role can put orders on another day. */
final class WooPlanTest extends PlanCase
{
    use WooThere;

    /** @var list<string> */
    protected array $connectionsToTransact = ['owner'];

    protected function rights(): void
    {
        config(['database.default' => 'owner']);
        DB::statement("update plans set orders = 3 where code = 'start'");
    }

    public function test_when_the_plan_is_full_the_orders_wait_and_come_later(): void
    {
        $this->openWoo();
        $this->orders(4, '2027-03-05');
        Carbon::setTestNow('2027-03-25 12:00:00');
        $this->sells(101);
        $this->read();
        $this->assertSame([4, 'plan'], [Order::query()->count(), WooOrder::query()->sole()->why]);
        $this->has('karbar', '2027-12-31');
        $this->read();
        $this->assertSame([5, 'made'], [Order::query()->count(), WooOrder::query()->sole()->state]);
    }
}
