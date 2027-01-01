<?php

namespace App\Modules\AdMaking\Actions;

use App\Modules\AdMaking\Jobs\MakeAd;
use App\Modules\AdMaking\Making;
use App\Modules\AdMaking\Models\MadeAd;
use App\Modules\AdMaking\Models\MakerAccount;
use App\Modules\Catalogue\Claims;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Shopfront\Models\ShopPicture;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** From here on the ad stays as it is, and is made in the ad account of the seller. */
final class PressAd
{
    public function __construct(private readonly AuditLog $audit) {}

    /** @throws ValidationException */
    public function __invoke(Shop $shop, int $id): void
    {
        $no = fn (string $field, string $why, array $with = []): never => throw ValidationException::withMessages([$field => __("ad_making.$why", $with)]);

        DB::transaction(function () use ($shop, $id, $no): void {
            // One after the other, so that ten stay ten.
            $account = MakerAccount::query()->lockForUpdate()->first();
            $account !== null && $account->isReady() || $no('press', 'no_account');
            $ad = MadeAd::query()->lockForUpdate()->findOrFail($id);
            $ad->state === 'draft' || $no('press', 'pressed');
            MadeAd::query()->where('asked_at', '>', now()->subDay())->count() < Making::A_DAY || $no('press', 'enough', ['most' => Making::A_DAY]);

            $product = Product::query()->where('status', 'live')->find($ad->product_id) ?? $no('press', 'product_gone');
            Making::isShown($shop, $product) || $no('press', 'shut');
            foreach (['text' => $ad->text, 'day_amount' => $ad->day_amount, 'days' => $ad->days, 'picture' => $ad->picture_id] as $field => $value) {
                $value === null && $no($field, "no_$field");
            }
            $claims = Claims::flat(array_diff_key(Claims::in($product->name, $ad->text), array_flip($product->papers ?? [])));
            $claims === [] || $no('text', 'claims', ['words' => implode(', ', $claims)]);
            ShopPicture::query()->whereKey($ad->picture_id)->exists() || $no('picture', 'no_picture');

            $ad->setRelation('product', $product);
            $ad->update(['frozen' => Making::freeze($ad, $account, $shop, now()), 'once_key' => (string) Str::uuid(), 'state' => 'asked', 'asked_at' => now(), 'next_at' => now()]);
            $this->audit->write('ad_making.pressed', $ad, [], ['product' => $product->name, 'day' => $ad->day_amount, 'days' => $ad->days]);
            MakeAd::dispatch($shop->id, $ad->id)->afterCommit();
        });
    }
}
