<?php

namespace App\Modules\Messages\Actions;

use App\Modules\Balance\Wallet;
use App\Modules\Messages\Enums\News;
use App\Modules\Messages\Jobs\SendText;
use App\Modules\Messages\Letters;
use App\Modules\Messages\Models\SentMessage;
use App\Modules\Orders\Actions\History;
use App\Modules\Orders\Models\Order;
use App\Modules\Shops\Models\Shop;
use App\Support\Day;
use Illuminate\Support\Facades\DB;

/** Puts messages about orders in the queue: each at most once, and never more in a day than the shop may. */
final class SendNews
{
    /**
     * @param  list<int>  $orderIds
     * @return array{started: int, parts: int, not: array<int, string>} not: order id => why
     */
    public function __invoke(Shop $shop, array $orderIds, News $news): array
    {
        [$told, $jobs] = DB::transaction(function () use ($shop, $orderIds, $news): array {
            // One at a time in a shop, so the limit of the day is counted right.
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["messages $shop->id"]);

            $orders = Order::query()->whereKey($orderIds)->orderBy('id')->lockForUpdate()->get();
            $left = self::left();
            // Of two that send at once the second waits above. The chat may take money meanwhile; then the database says no.
            $money = Wallet::enoughFor('sms') ?? $left;
            $told = ['started' => 0, 'parts' => 0, 'not' => array_fill_keys(array_diff($orderIds, $orders->pluck('id')->all()), 'step')];
            $jobs = [];

            foreach (Letters::for($orders, $news, $shop) as $letter) {
                $why = $letter->why ?? match (true) {
                    $letter->size->parts > $left => 'limit',
                    $letter->size->parts > $money => 'money',
                    default => null,
                };
                if ($why !== null) {
                    $told['not'][$letter->order->id] = $why;

                    continue;
                }

                $message = SentMessage::query()->create(['order_id' => $letter->order->id, 'news' => $news, 'text' => $letter->text, 'parts' => $letter->size->parts]);
                if ($news === News::Ask) {
                    $letter->order->update(['asked_advance' => $letter->due]);
                    History::add($letter->order, 'asked');
                }
                $left -= $letter->size->parts;
                $money -= $letter->size->parts;
                $told['started']++;
                $told['parts'] += $letter->size->parts;
                $jobs[] = $message->id;
            }

            return [$told, $jobs];
        });

        foreach ($jobs as $id) {
            SendText::dispatch($shop->id, $id);
        }

        return $told;
    }

    /** How many SMS this shop may still send today. */
    public static function left(): int
    {
        $used = (int) SentMessage::query()->where('created_at', '>=', Day::start(Day::first(now())))->whereNotIn('state', SentMessage::FREE)->sum('parts');

        return max(0, (int) config('poshora.sms_limits.shop') - $used);
    }
}
