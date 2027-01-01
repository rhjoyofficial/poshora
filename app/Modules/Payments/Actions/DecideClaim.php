<?php

namespace App\Modules\Payments\Actions;

use App\Modules\Orders\Actions\History;
use App\Modules\Orders\Actions\TakePayment;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\OrderRefused;
use App\Modules\Payments\Models\PayClaim;
use App\Modules\Payments\PayRefused;
use App\Support\Audit\AuditLog;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Somebody has looked whether the money of a buyer is there. */
final class DecideClaim
{
    public function __construct(private readonly TakePayment $take, private readonly AuditLog $audit) {}

    /**
     * It is there. No more counts for the order than the order still takes.
     *
     * @param  int  $came  poisha, as it stands in the message or the app
     * @return int what came and has no place on the order
     *
     * @throws PayRefused
     */
    public function yes(int $claimId, int $came, bool $byItself = false): int
    {
        try {
            return DB::transaction(function () use ($claimId, $came, $byItself): int {
                [$claim, $order] = $this->hold($claimId);
                $sum = $claim->forOrder($came);
                $place = min($sum, $order->toCollect());
                // Money that finds no place needs a person who sends it back.
                if ($place < 1 || ($byItself && $place < $sum)) {
                    throw new PayRefused('closed');
                }
                if ($byItself) {
                    self::notTooMuch($order, $came);
                    History::add($order, 'claim_by_phone');
                }
                $claim->update(['state' => 'yes', 'came' => $came, 'by_itself' => $byItself, 'by_name' => History::person()]);
                try {
                    // The key of the claim came from the buyer's form and may stand on another line already. This claim is
                    // locked and still waiting, so it cannot be counted twice without it.
                    ($this->take)($order->id, $place, $claim->how, $claim->trx, (string) Str::uuid(), claimId: $claim->id);
                } catch (OrderRefused) {
                    throw new PayRefused('closed');
                }
                $this->audit->write('pay.claim_yes', $claim, null, ['order' => $order->number, 'came' => $came, 'by_itself' => $byItself]);

                return $sum - $place;
            });
        } catch (UniqueConstraintViolationException) {
            // It counts already, here or in another shop of the same owner.
            throw new PayRefused('used');
        } catch (QueryException $e) {
            // A person has said of this number that nothing came. No machine knows better.
            throw $byItself && $e->getCode() === 'PS006' ? new PayRefused('decided') : $e;
        }
    }

    /**
     * @param  value-of<PayClaim::REASONS>  $reason
     *
     * @throws PayRefused
     */
    public function no(int $claimId, string $reason): void
    {
        DB::transaction(function () use ($claimId, $reason): void {
            [$claim, $order] = $this->hold($claimId);
            $claim->update(['state' => 'no', 'reason' => $reason, 'by_name' => History::person()]);
            History::add($order, "claim_$reason");
            $this->audit->write('pay.claim_no', $claim, null, ['order' => $order->number, 'reason' => $reason]);
        });
    }

    /**
     * What one order and one shop may get without anybody looking.
     *
     * @throws PayRefused
     */
    private static function notTooMuch(Order $order, int $came): void
    {
        // One after the other, or two at once would each see room for themselves.
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["by itself $order->shop_id"]);
        $before = fn () => PayClaim::query()->where('state', 'yes')->where('by_itself', true);
        if ((int) $before()->where('order_id', $order->id)->sum('came') + $came > (int) config('poshora.pay_phones.most') * 100
            || (int) $before()->where('decided_at', '>', now()->subDay())->sum('came') + $came > (int) config('poshora.pay_phones.most_a_day') * 100) {
            throw new PayRefused('much');
        }
    }

    /**
     * The order first, as everywhere, so that two people never wait for each other.
     *
     * @return array{PayClaim, Order}
     */
    private function hold(int $claimId): array
    {
        $order = Order::withBinned()->lockForUpdate()->whereKey(PayClaim::query()->whereKey($claimId)->valueOrFail('order_id'))->firstOrFail();
        $claim = PayClaim::query()->lockForUpdate()->findOrFail($claimId);
        if ($claim->state !== 'waiting') {
            throw new PayRefused('decided');
        }

        return [$claim, $order];
    }
}
