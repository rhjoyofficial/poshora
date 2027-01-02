<?php

namespace App\Modules\Leaving;

use App\Modules\Balance\Wallet;
use App\Modules\Help\SupportLook;
use App\Modules\Leaving\Jobs\TellOwner;
use App\Modules\Names\Models\BoughtName;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Models\PayClaim;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Payouts\Dues;
use App\Modules\Plans\Room;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use Illuminate\Support\Facades\DB;

/** The shop page stops at once. For thirty days everything can still come back. */
final class CloseShop
{
    public function __construct(private readonly AuditLog $audit, private readonly Dues $dues) {}

    public function close(Shop $shop): void
    {
        DB::transaction(function () use ($shop): void {
            $now = $this->there($shop);
            if ($now->status === 'closed') {
                return;
            }
            $before = $now->status;
            $now->update(['status' => 'closed']);
            $this->audit->write('shop.closed', $now, ['status' => $before], ['status' => 'closed']);
            // If it comes back, the owner is asked again.
            SupportLook::query()->whereNull('ended_at')->get()->each(fn (SupportLook $look) => $look->update(['ended_at' => now()]));
            TellOwner::dispatch($shop->id, 'shop_closed');
        });
    }

    /** It comes back paused, so buyers see it only after the owner has looked. */
    public function reopen(Shop $shop): void
    {
        DB::transaction(function () use ($shop): void {
            $now = $this->there($shop);
            if ($now->status !== 'closed') {
                return;
            }
            // A deletion that broke off may have put it there already.
            Gone::drop($now);
            $now->update(['status' => 'paused']);
            $this->audit->write('shop.came_back', $now, ['status' => 'closed'], ['status' => 'paused']);
        });
    }

    /** Looked at again after waiting: in the same moment it may have been deleted. */
    private function there(Shop $shop): Shop
    {
        return Shop::query()->whereKey($shop->id)->whereNull('forgotten_at')->lockForUpdate()->first() ?? abort(404);
    }

    /** @return array{orders: int, courier: int, paying: int, balance: int, name: string|null, until: string|null} what is not finished yet; money in poisha */
    public function open(): array
    {
        $name = BoughtName::mine()->first();

        return [
            'orders' => Order::query()->whereIn('state', ['new', 'confirmed', 'packed', 'sent'])->count(),
            'courier' => array_sum(array_map(fn (array $row) => max(0, $row['owed']), $this->dues->all())),
            'paying' => (int) PayTry::query()->whereIn('state', ['paying', 'unsure'])->sum('amount') + (int) PayTry::withoutPlace()->sum('amount') + (int) PayClaim::waiting()->sum('asked'),
            'balance' => Wallet::paidLeft(),
            'name' => $name?->name,
            // Before this day it cannot be taken along, and then it goes with the shop.
            'name_from' => $name === null || $name->movesFrom()?->isPast() === true ? null : ($name->movesFrom() ?? now()->addDays(BoughtName::STAYS))->setTimezone('Asia/Dhaka')->toDateString(),
            'until' => Room::now()->plan === 'start' ? null : Room::now()->untilDay,
        ];
    }
}
