<?php

namespace App\Modules\Payments\Actions;

use App\Modules\Couriers\Models\Parcel;
use App\Modules\Orders\Actions\History;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Contracts\PayDoor;
use App\Modules\Payments\Models\PayBack;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Payments\PayFailed;
use App\Modules\Payments\PayRefused;
use App\Support\Audit\AuditLog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Sends money back to the wallet it came from. */
final class GiveBack
{
    /** Their rules: so many days, so many parts, and not the same amount again within so many minutes. */
    public const DAYS = 60;

    private const PARTS = 10;

    private const APART = 10;

    public function __construct(private readonly PayDoor $door, private readonly SettleBack $settle, private readonly AuditLog $audit) {}

    /** @throws PayRefused */
    public function __invoke(int $tryId, int $amount, string $onceKey): PayBack
    {
        $back = $this->begin($tryId, $amount, $onceKey);
        // The same form sent twice: the first one is on its way.
        if (! $back->wasRecentlyCreated) {
            return $back;
        }

        $try = PayTry::query()->with(['account', 'order' => fn ($order) => $order->withoutGlobalScope('bin')])->findOrFail($tryId);
        try {
            $trx = $this->door->giveBack($try->words() ?? throw new PayFailed('keys'), (string) $try->payment_id, (string) $try->trx_id, $amount, (string) $try->order?->number);
        } catch (PayFailed $e) {
            $this->settle->trouble($back->id, $e);
            $try->turnedAway($e);

            return $back->refresh();
        } catch (Throwable $e) {
            $this->settle->trouble($back->id, new PayFailed('unsure'));
            report($e);

            return $back->refresh();
        }
        $this->settle->done($back->id, $trx);

        return $back->refresh();
    }

    /** A parcel that has arrived or came back keeps its line. The order says that it is over. */
    public static function withRider(Order $order): bool
    {
        return ! in_array($order->state, [OrderState::Delivered, OrderState::Returned], true) && Parcel::query()->alive()->where('order_id', $order->id)->exists();
    }

    private function begin(int $tryId, int $amount, string $onceKey): PayBack
    {
        $orderId = (int) PayTry::query()->whereKey($tryId)->valueOrFail('order_id');

        try {
            return DB::transaction(function () use ($tryId, $orderId, $amount, $onceKey): PayBack {
                $order = Order::withBinned()->lockForUpdate()->findOrFail($orderId);
                $try = PayTry::query()->with('account')->lockForUpdate()->findOrFail($tryId);
                $same = PayBack::query()->where('once_key', $onceKey)->first();
                if ($same !== null) {
                    return $same;
                }
                $backs = $try->backs()->where('state', '<>', 'failed')->get();
                $why = match (true) {
                    $try->state !== 'paid', $try->settled_at !== null, $amount < 100, $amount > ($try->may_go_back ?? $try->amount) - $backs->sum('amount') => 'more',
                    $try->words() === null => 'off',
                    $try->paid_at?->lt(now()->subDays(self::DAYS)) === true => 'late',
                    $backs->contains(fn (PayBack $one) => in_array($one->state, ['asking', 'unsure'], true)) => 'open',
                    $backs->count() >= self::PARTS => 'many',
                    $backs->contains(fn (PayBack $one) => $one->amount === $amount && $one->created_at->gt(now()->subMinutes(self::APART))) => 'soon',
                    // The rider was told what to collect, and that stands until the parcel is over.
                    $try->placed_at !== null && self::withRider($order) => 'parcel',
                    // Given back by hand before.
                    $try->placed_at !== null && $order->paid < $amount => 'more',
                    default => null,
                };
                if ($why !== null) {
                    throw new PayRefused($why);
                }

                $back = PayBack::query()->create(['try_id' => $tryId, 'amount' => $amount, 'once_key' => $onceKey, 'by_name' => History::person(), 'next_ask_at' => now()->addMinutes(3)]);
                $this->audit->write('pay.back', $order, null, ['amount' => $amount, 'trx' => $try->trx_id]);

                return $back;
            });
        } catch (QueryException $e) {
            throw match ($e->getCode()) {
                'PS009' => new PayRefused('more'),
                '23505' => new PayRefused('open'),
                default => $e,
            };
        }
    }
}
