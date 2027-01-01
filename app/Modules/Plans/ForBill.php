<?php

namespace App\Modules\Plans;

use App\Modules\Payments\Contracts\PaidFor;
use App\Modules\Payments\Models\PayAccount;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Payments\PayKeys;
use App\Modules\Plans\Models\Bill;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class ForBill implements PaidFor
{
    public function __construct(private readonly int $id) {}

    public function ids(): array
    {
        return ['bill_id' => $this->id];
    }

    public function not(int $amount): ?string
    {
        // One for the whole shop: with two bills open at once a shop could pay for the same month twice.
        DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['bills '.app(Tenant::class)->requireShopId()]);
        $bill = Bill::query()->find($this->id);

        return match (true) {
            $bill === null, $bill->state !== 'open' => 'closed',
            // Being paid, or paid and not written on its bill yet.
            $this->tries()->where(fn (Builder $some) => $some->whereIn('state', ['paying', 'unsure'])->orWhere(fn (Builder $one) => $one->where('state', 'paid')->whereNull('placed_at')))->exists() => 'open',
            // An unpaid bill holds no price: it is paid at the price of the day or not at all.
            $amount !== $bill->amount + $bill->vat, ! self::priceStands($bill) => 'amount',
            default => null,
        };
    }

    private static function priceStands(Bill $bill): bool
    {
        return match ($bill->what) {
            'balance' => DB::table('top_up_choices')->where('amount', $bill->price)->exists(),
            // Also whether the name can still be had, as far as we know.
            'name', 'renew' => (bool) DB::scalar('select name_can_be_paid(?)', [$bill->id]),
            'plan' => $bill->price === (int) DB::table('plans')->where('code', $bill->plan)->value('price'),
        };
    }

    public function account(): ?PayAccount
    {
        return null;
    }

    public function keys(): ?PayKeys
    {
        return Ours::keys();
    }

    public function tries(): Builder
    {
        return PayTry::query()->whereNotNull('bill_id');
    }
}
