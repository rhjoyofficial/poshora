<?php

namespace App\Modules\Payments\Actions;

use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Contracts\PayDoor;
use App\Modules\Payments\Models\PayAccount;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Payments\PayFailed;
use App\Modules\Payments\PayRefused;
use App\Modules\Payments\Taking;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Opens a payment page for an order. No money moves here. */
final class BeginPay
{
    /** Pages opened for one order in an hour. */
    private const MOST = 10;

    public function __construct(private readonly PayDoor $door) {}

    /**
     * @param  int  $amount  poisha
     * @param  Closure(string): string  $back  the address the buyer comes back to, made from the name of the try
     *
     * @throws PayRefused
     */
    public function __invoke(int $orderId, int $amount, string $onceKey, Closure $back): PayTry
    {
        $account = PayAccount::current()->where('state', 'ready')->first() ?? throw new PayRefused('off');

        // Our line comes first. A page of theirs that we know nothing about could never be found again.
        $try = DB::transaction(function () use ($orderId, $amount, $onceKey, $account): PayTry {
            $order = Order::query()->lockForUpdate()->find($orderId);
            $same = PayTry::query()->where('once_key', $onceKey)->where('order_id', $orderId)->first();
            if ($same !== null) {
                return $same;
            }
            $not = Taking::not($order, $amount);
            if ($not !== null) {
                throw new PayRefused($not);
            }
            if (PayTry::query()->where('order_id', $orderId)->where('created_at', '>', now()->subHour())->count() >= self::MOST) {
                throw new PayRefused('many');
            }

            return PayTry::query()->create([
                'order_id' => $orderId, 'account_id' => $account->id, 'amount' => $amount, 'once_key' => $onceKey, 'invoice' => 'P'.Str::upper(Str::random(24)),
            ]);
        });
        if (! $try->wasRecentlyCreated) {
            // Pressed twice. Without a page the first press is still asking for one, or got none.
            return $try->link !== null && $try->state === 'made' ? $try : throw new PayRefused('away');
        }

        try {
            $page = $this->door->begin($account->words(), $try->invoice, $amount, $back($try->invoice));
        } catch (PayFailed $e) {
            PayTry::query()->whereKey($try->id)->where('state', 'made')->update(['state' => 'failed', 'reason' => $e->why]);
            $account->turnedAway($e);

            throw new PayRefused($e->why === 'keys' ? 'off' : 'away');
        }
        $try->update(['payment_id' => $page['id'], 'link' => $page['link']]);

        return $try;
    }
}
