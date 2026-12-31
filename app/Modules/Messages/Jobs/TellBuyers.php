<?php

namespace App\Modules\Messages\Jobs;

use App\Modules\Messages\Actions\SendNews;
use App\Modules\Messages\AutoNews;
use App\Modules\Messages\Enums\News;
use App\Modules\Orders\Actions\History;
use App\Modules\Orders\Models\Order;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/** News of one kind that a shop lets go by itself. The same rules as by hand, so nobody is told twice. */
final class TellBuyers implements ShouldQueue
{
    use Queueable;

    // The database gives the lines out again.
    public int $tries = 1;

    /** @param list<int> $orderIds */
    public function __construct(public readonly int $shopId, public readonly News $news, public readonly array $orderIds)
    {
        $this->onQueue('messages');
    }

    public function handle(Tenant $tenant, SendNews $send): void
    {
        $shop = Shop::query()->find($this->shopId);
        if ($shop === null) {
            return;
        }
        $tenant->run($shop, function () use ($shop, $send): void {
            // Switched off or closed meanwhile.
            $not = $shop->status === 'closed' || ! AutoNews::all()[$this->news->value] ? [] : $send($shop, $this->orderIds, $this->news, true)['not'];
            // A typed code comes a little after the parcel. The others have been told, or never will be by us.
            $wait = array_keys($not, 'no_code', true);
            DB::table('news_due')->where('shop_id', $shop->id)->where('news', $this->news->value)->whereIn('order_id', array_diff($this->orderIds, $wait))->delete();
            // The order goes on without its SMS, and says so.
            $short = array_keys(array_filter($not, fn (string $why) => in_array($why, ['money', 'limit', 'again'], true)));
            foreach (Order::query()->whereKey($short)->get() as $order) {
                History::add($order, 'sms_not_'.$not[$order->id]);
            }
        });
    }
}
