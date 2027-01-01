<?php

namespace App\Modules\Plans\Actions;

use App\Modules\Payments\Actions\BeginPay;
use App\Modules\Payments\PayRefused;
use App\Modules\Plans\ForBill;
use App\Modules\Plans\Models\Bill;
use App\Modules\Shops\Models\Shop;
use Closure;
use Illuminate\Support\Facades\DB;

/** A bill of ours and the page where it is paid. The same press sent twice is one bill. */
final class OpenBill
{
    public function __construct(private readonly BeginPay $begin) {}

    /**
     * @param  array<string, string|int>  $what  a plan and months, an amount for the balance, or a name
     * @param  int  $seen  the sum that stood on the page
     * @param  (Closure(Bill): mixed)|null  $with  what is written down together with the bill. For a key that came before it gets the old bill and can refuse
     * @return string where the browser goes to pay
     *
     * @throws PayRefused
     */
    public function __invoke(Shop $shop, array $what, int $seen, string $key, ?Closure $with = null): string
    {
        // A no of the database would end the transaction, so a second press waits for the first one.
        $bill = DB::transaction(function () use ($key, $what, $with): Bill {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["bill $key"]);

            $same = Bill::query()->where('once_key', $key)->first();
            if ($same !== null) {
                // For something else it is refused below, and nobody has to look further.
                $with === null || array_diff_assoc($what, $same->only(array_keys($what))) !== [] || $with($same);

                return $same;
            }
            $bill = Bill::query()->create(['once_key' => $key, ...$what])->refresh();
            $with === null ?: $with($bill);

            return $bill;
        });
        // The form was used for something else before, or the price is another one now.
        if ($bill->amount + $bill->vat !== $seen || array_diff_assoc($what, $bill->only(array_keys($what))) !== []) {
            throw new PayRefused('changed');
        }

        return (string) ($this->begin)(new ForBill($bill->id), $seen, $key, fn (string $invoice) => route('plan.back', [$shop, $invoice]))->link;
    }

    /** The reason in words that fit a page about paying us. */
    public static function why(PayRefused $e): string
    {
        return __('plans.refused.'.(in_array($e->why, ['open', 'many', 'off', 'away'], true) ? $e->why : 'changed'));
    }
}
