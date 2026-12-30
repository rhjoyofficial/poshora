<?php

namespace App\Modules\Ads\Actions;

use App\Modules\Ads\Enums\AdPlace;
use App\Modules\Ads\Models\AdAccount;
use App\Modules\Ads\Models\AdEvent;
use App\Modules\Shopfront\Models\ShopFront;
use App\Support\Audit\AuditLog;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The shop's own pixels and their keys. A key comes in once and is never shown again. */
final class SaveAds
{
    public function __construct(private readonly AuditLog $audit) {}

    /**
     * @param  array<string, string|null>  $codes  place => number, null = none
     * @param  array<string, string|null>  $keys  place => new key, null = as it was
     * @param  'placed'|'confirmed'  $countOn
     */
    public function __invoke(array $codes, #[\SensitiveParameter] array $keys, string $countOn, bool $match, mixed $seen): void
    {
        DB::transaction(function () use ($codes, $keys, $countOn, $match, $seen): void {
            $front = ShopFront::query()->lockForUpdate()->firstOrFail();
            $accounts = AdAccount::query()->lockForUpdate()->get();
            if (! is_string($seen) || ! hash_equals(self::sign($front, $accounts), $seen)) {
                throw ValidationException::withMessages(['seen' => __('seller.changed_by_other')]);
            }
            $before = self::told($front, $accounts);

            foreach (AdPlace::cases() as $place) {
                $this->place($place, $accounts->firstWhere('place', $place), $codes[$place->value] ?? null, $keys[$place->value] ?? null, $countOn);
            }
            $front->update(['ads_count_on' => $countOn, 'ads_match' => $match]);

            $after = self::told($front, AdAccount::query()->get());
            if ($after !== $before) {
                $this->audit->write('ads.saved', $front, $before, $after);
            }
        });
    }

    private function place(AdPlace $place, ?AdAccount $kept, ?string $code, #[\SensitiveParameter] ?string $key, string $countOn): void
    {
        if ($code === null) {
            if ($key !== null) {
                throw ValidationException::withMessages(["codes.$place->value" => __('ads.code_first')]);
            }
            $kept?->delete();

            return;
        }

        $moved = $kept !== null && $kept->code !== $code;
        // The old key opens the old pixel. With the new one it would be refused, and nobody would know why.
        if ($moved && $kept->secret !== null && $key === null) {
            throw ValidationException::withMessages(["keys.$place->value" => __('ads.key_again')]);
        }
        if ($countOn === 'confirmed' && $place->takesKey() && $key === null && $kept?->secret === null) {
            throw ValidationException::withMessages(["keys.$place->value" => __('ads.key_for_confirmed')]);
        }

        $account = $kept ?? new AdAccount(['place' => $place]);
        $account->code = $code;
        if ($key !== null) {
            $account->fill(['secret' => $key, 'key_end' => substr($key, -4)]);
        }
        if ($moved || $key !== null) {
            $account->fill(['state' => 'new', 'heard_at' => null]);
            // What waited while the keys were wrong goes out now.
            AdEvent::query()->where('place', $place)->where('state', 'waiting')->update(['try_at' => now()]);
        }
        $account->save();
    }

    /** @param Collection<int, AdAccount> $accounts */
    public static function sign(ShopFront $front, Collection $accounts): string
    {
        return substr(sha1(json_encode([self::told($front, $accounts), $accounts->sortBy('place.value')->map(fn (AdAccount $one) => hash('sha256', (string) $one->secret))->values()], JSON_THROW_ON_ERROR)), 0, 16);
    }

    /**
     * What may be written down about it: never a key.
     *
     * @param  Collection<int, AdAccount>  $accounts
     * @return array<string, mixed>
     */
    private static function told(ShopFront $front, Collection $accounts): array
    {
        $told = ['count_on' => $front->ads_count_on, 'match' => $front->ads_match];
        foreach (AdPlace::cases() as $place) {
            $one = $accounts->firstWhere('place', $place);
            $told[$place->value] = $one?->code;
            $told["{$place->value}_key"] = $one?->key_end;
        }

        return $told;
    }
}
