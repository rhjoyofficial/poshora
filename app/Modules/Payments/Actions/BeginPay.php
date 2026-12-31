<?php

namespace App\Modules\Payments\Actions;

use App\Modules\Payments\Contracts\PaidFor;
use App\Modules\Payments\Contracts\PayDoor;
use App\Modules\Payments\ForOrder;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Payments\PayFailed;
use App\Modules\Payments\PayRefused;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Opens a payment page for an order or a bill. No money moves here. */
final class BeginPay
{
    /** Pages opened for one thing in an hour. */
    private const MOST = 10;

    public function __construct(private readonly PayDoor $door) {}

    /**
     * @param  int|PaidFor  $for  a number means an order
     * @param  int  $amount  poisha
     * @param  Closure(string): string  $back  the address the buyer comes back to, made from the name of the try
     *
     * @throws PayRefused
     */
    public function __invoke(int|PaidFor $for, int $amount, string $onceKey, Closure $back): PayTry
    {
        $for = is_int($for) ? new ForOrder($for) : $for;
        $keys = $for->keys() ?? throw new PayRefused('off');

        // Our line comes first. A page of theirs that we know nothing about could never be found again.
        $try = DB::transaction(function () use ($for, $amount, $onceKey): PayTry {
            // Asked first, because it also makes everybody else wait.
            $not = $for->not($amount);
            $same = PayTry::query()->where('once_key', $onceKey)->first();
            if ($same !== null) {
                // The mark of another order means that the form was put together by somebody.
                return $same->only(array_keys($for->ids())) == $for->ids() ? $same : throw new PayRefused('changed');
            }
            if ($not !== null) {
                throw new PayRefused($not);
            }
            if ($for->tries()->where('created_at', '>', now()->subHour())->count() >= self::MOST) {
                throw new PayRefused('many');
            }

            return PayTry::query()->create([
                ...$for->ids(), 'account_id' => $for->account()?->id, 'amount' => $amount, 'once_key' => $onceKey, 'invoice' => 'P'.Str::upper(Str::random(24)),
            ]);
        });
        if (! $try->wasRecentlyCreated) {
            // Pressed twice. Without a page the first press is still asking for one, or got none.
            return $try->link !== null && $try->state === 'made' ? $try : throw new PayRefused('away');
        }

        try {
            $page = $this->door->begin($keys, $try->invoice, $amount, $back($try->invoice));
        } catch (PayFailed $e) {
            PayTry::query()->whereKey($try->id)->where('state', 'made')->update(['state' => 'failed', 'reason' => $e->why]);
            $try->turnedAway($e);

            throw new PayRefused($e->why === 'keys' ? 'off' : 'away');
        }
        $try->update(['payment_id' => $page['id'], 'link' => $page['link']]);

        return $try;
    }
}
