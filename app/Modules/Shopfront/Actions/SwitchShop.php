<?php

namespace App\Modules\Shopfront\Actions;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Opens the shop to buyers, or closes it for a while. Orders already made can still be followed. */
final class SwitchShop
{
    public function __construct(private readonly AuditLog $audit) {}

    /** @return array{product: bool, delivery: bool} what a shop needs before a buyer can order anything. A site that sells nothing needs neither. */
    public static function ready(ShopFront $front): array
    {
        return [
            'product' => ! $front->sells || Product::query()->where('status', 'live')->whereHas('variants')->exists(),
            'delivery' => ! $front->sells || $front->delivers(),
        ];
    }

    /** @return bool whether it is open now */
    public function open(Shop $shop): bool
    {
        return $this->change($shop, ['draft', 'paused'], 'live', 'shop.went_live');
    }

    /** @return bool whether it is paused now */
    public function pause(Shop $shop): bool
    {
        return $this->change($shop, ['live'], 'paused', 'shop.paused');
    }

    /** @param list<string> $from */
    private function change(Shop $shop, array $from, string $to, string $action): bool
    {
        return DB::transaction(function () use ($shop, $from, $to, $action): bool {
            // The settings page takes the same lock, so the delivery charge cannot
            // be emptied at the very moment the shop opens.
            $front = ShopFront::query()->lockForUpdate()->firstOrFail();
            $before = Shop::query()->whereKey($shop->id)->lockForUpdate()->firstOrFail();

            if (! in_array($before->status, $from, true)) {
                return $before->status === $to;
            }
            if ($to === 'live' && in_array(false, self::ready($front), true)) {
                throw ValidationException::withMessages(['open' => __('seller.not_ready')]);
            }

            $before->update(['status' => $to]);
            $this->audit->write($action, $before);

            return true;
        });
    }
}
