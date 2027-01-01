<?php

namespace App\Modules\Shopfront\Actions;

use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shopfront\Site;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use App\Support\Stamp;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** What kind of site it is, and whether it sells. Goods and orders stay where they are. */
final class SetSite
{
    public const FIELDS = ['site', 'sells'];

    public function __construct(private readonly AuditLog $audit) {}

    /** @param bool $mayOpen whether this person may open and close the shop. To stop selling is the same to buyers as a closed shop. */
    public function __invoke(Shop $shop, Site $site, bool $sells, mixed $seen, bool $mayOpen): void
    {
        DB::transaction(function () use ($shop, $site, $sells, $seen, $mayOpen): void {
            // The same lock as opening the shop takes.
            $front = ShopFront::query()->lockForUpdate()->firstOrFail();
            Stamp::check($front, self::FIELDS, $seen);
            $before = ['site' => $front->site->value, 'sells' => $front->sells];
            if ($sells !== $before['sells'] && ! $mayOpen) {
                throw ValidationException::withMessages(['sells' => __('seller.sells_owner')]);
            }
            $front->fill(['site' => $site, 'sells' => $sells]);

            // An open shop must be able to take the first order at once.
            if ($sells && ! $before['sells'] && Shop::query()->whereKey($shop->id)->value('status') === 'live' && in_array(false, SwitchShop::ready($front), true)) {
                throw ValidationException::withMessages(['sells' => __('seller.sells_not_ready')]);
            }
            $front->save();
            $after = ['site' => $site->value, 'sells' => $sells];
            $before === $after || $this->audit->write('site.changed', $front, $before, $after);
        });
    }
}
