<?php

namespace App\Modules\Messages\Jobs;

use App\Modules\Balance\Jobs\TellOfBalance;
use App\Modules\Messages\Actions\SendNews;
use App\Modules\Messages\AutoNews;
use App\Modules\Messages\Enums\News;
use App\Modules\Orders\Actions\History;
use App\Modules\Orders\Models\Order;
use App\Modules\Plans\Ours;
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
        // A worker that stood still may start again in the night. The lines stay, and are given out in the morning.
        $hour = (int) now('Asia/Dhaka')->format('G');
        if ($shop === null || $hour < 8 || $hour > 21) {
            return;
        }
        $tenant->run($shop, function () use ($shop, $send): void {
            // What another worker has done meanwhile, or what is no news any more, has no line now.
            $lines = DB::table('news_due')->where('shop_id', $shop->id)->where('news', $this->news->value)->whereIn('order_id', $this->orderIds);
            /** @var list<int> $orders */
            $orders = $lines->clone()->orderBy('order_id')->pluck('order_id')->all();
            // Switched off or closed meanwhile.
            $not = $orders === [] || $shop->status === 'closed' || ! AutoNews::all()[$this->news->value] ? [] : $send($shop, $orders, $this->news, true)['not'];
            // A typed code comes a little after the parcel, and the answer to a payment too. The others have been told, or never will be by us.
            $wait = array_keys(array_filter($not, fn (string $why) => in_array($why, ['no_code', 'paying'], true)));
            $lines->clone()->whereNotIn('order_id', $wait)->delete();
            // The order goes on without its SMS, and says so.
            $quiet = ['step', 'told', 'stopped', 'no_code', 'paying'];
            $short = array_filter($not, fn (string $why) => ! in_array($why, $quiet, true));
            foreach (Order::query()->whereKey(array_keys($short))->get() as $order) {
                $why = $short[$order->id];
                // The rest is a text that cannot be filled, or got too long.
                History::add($order, 'sms_not_'.(in_array($why, ['money', 'limit', 'again'], true) ? $why : 'text'));
            }
            if (in_array('money', $not, true) && Ours::ready()) {
                TellOfBalance::dispatch($shop->id, 'empty');
            }
        });
    }
}
