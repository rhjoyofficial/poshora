<?php

namespace App\Modules\Messages\Actions;

use App\Modules\Balance\Wallet;
use App\Modules\Messages\Enums\News;
use App\Modules\Messages\Jobs\SendText;
use App\Modules\Messages\Letters;
use App\Modules\Messages\Models\SentMessage;
use App\Modules\Orders\Actions\History;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\PayClaim;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Shops\Models\Shop;
use App\Support\Day;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/** Puts messages about orders in the queue: each at most once, and never more in a day than the shop may. */
final class SendNews
{
    /**
     * @param  list<int>  $orderIds
     * @param  bool  $byItself  nobody looked at the orders, and anybody can order with the number of somebody else
     * @return array{started: int, parts: int, not: array<int, string>} not: order id => why
     */
    public function __invoke(Shop $shop, array $orderIds, News $news, bool $byItself = false): array
    {
        try {
            [$told, $jobs] = $this->write($shop, $orderIds, $news, $byItself);
        } catch (QueryException $e) {
            // The chat took money in the same moment, and nothing was written. What is left may still be enough for most.
            $e->getCode() === 'PS013' || throw $e;
            try {
                [$told, $jobs] = $this->write($shop, $orderIds, $news, $byItself);
            } catch (QueryException $again) {
                return $again->getCode() === 'PS013' ? ['started' => 0, 'parts' => 0, 'not' => array_fill_keys($orderIds, 'money')] : throw $again;
            }
        }

        foreach ($jobs as $id) {
            SendText::dispatch($shop->id, $id);
        }

        return $told;
    }

    /**
     * @param  list<int>  $orderIds
     * @return array{array{started: int, parts: int, not: array<int, string>}, list<int>} what to say, and the messages to send
     */
    private function write(Shop $shop, array $orderIds, News $news, bool $byItself): array
    {
        return DB::transaction(function () use ($shop, $orderIds, $news, $byItself): array {
            // One at a time in a shop, so the limit of the day is counted right.
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["messages $shop->id"]);

            $orders = Order::query()->whereKey($orderIds)->orderBy('id')->lockForUpdate()->get();
            $left = self::left();
            // Of two that send at once the second waits above. The chat may take money meanwhile; then the database says no.
            $money = Wallet::enoughFor('sms') ?? $left;
            $guard = $byItself && $news === News::Ask;
            // Two shops may be about to ask the same number.
            $guard && DB::select("select pg_advisory_xact_lock(hashtextextended('asks', 0))");
            $asked = $guard ? self::askedToday($orders->pluck('phone')->all()) : [];
            $asks = $guard ? (int) config('poshora.sms_limits.asks') - SentMessage::query()->where('news', News::Ask)->whereNotIn('state', SentMessage::FREE)->whereRaw("created_at > now() - interval '1 day'")->count() : 0;
            $paying = $news === News::Ask ? self::paying($orders->pluck('id')->all(), $guard) : [];
            $told = ['started' => 0, 'parts' => 0, 'not' => array_fill_keys(array_diff($orderIds, $orders->pluck('id')->all()), 'step')];
            $jobs = [];

            foreach (Letters::for($orders, $news, $shop, $byItself) as $letter) {
                $why = $letter->why ?? match (true) {
                    isset($paying[$letter->order->id]) => 'paying',
                    isset($asked[$letter->order->phone]) => 'again',
                    $guard && $asks < 1 => 'limit',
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
                    $letter->order->update(['asked_advance' => $letter->due + $letter->order->paid]);
                    History::add($letter->order, 'asked');
                }
                if ($guard) {
                    $asked[$letter->order->phone] = true;
                    $asks--;
                }
                $left -= $letter->size->parts;
                $money -= $letter->size->parts;
                $told['started']++;
                $told['parts'] += $letter->size->parts;
                $jobs[] = $message->id;
            }

            return [$told, $jobs];
        });
    }

    /**
     * Whom any shop has asked for money in the last day.
     *
     * @param  array<int, string>  $phones
     * @return array<string, true>
     */
    private static function askedToday(array $phones): array
    {
        $rows = DB::select('select asked_today(?) as phone', ['{'.implode(',', array_map(fn (string $phone) => '"'.addcslashes($phone, '"\\\\').'"', $phones)).'}']);

        return array_fill_keys(array_map(fn (object $row) => (string) ((array) $row)['phone'], $rows), true);
    }

    /**
     * Whoever has just paid must not be asked for the money again. Nobody does it who says so and waits for the shop.
     * While bKash has not answered yet, a person may still do it on purpose.
     *
     * @param  array<int, int>  $orders
     * @return array<int, true>
     */
    private static function paying(array $orders, bool $byItself): array
    {
        $said = PayClaim::waiting()->whereIn('order_id', $orders)->pluck('order_id');
        if (! $byItself) {
            return array_fill_keys($said->all(), true);
        }
        $open = PayTry::query()->whereIn('order_id', $orders)->whereIn('state', ['paying', 'unsure'])->pluck('order_id');

        return array_fill_keys([...$said, ...$open, ...PayTry::withoutPlace()->whereIn('order_id', $orders)->pluck('order_id')], true);
    }

    /** How many SMS this shop may still send today. */
    public static function left(): int
    {
        $used = (int) SentMessage::query()->where('created_at', '>=', Day::start(Day::first(now())))->whereNotIn('state', SentMessage::FREE)->sum('parts');

        return max(0, (int) config('poshora.sms_limits.shop') - $used);
    }
}
