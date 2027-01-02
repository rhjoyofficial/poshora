<?php

namespace App\Modules\Couriers\Actions;

use App\Modules\Couriers\CourierDesk;
use App\Modules\Couriers\CourierFailed;
use App\Modules\Couriers\Enums\CourierName;
use App\Modules\Couriers\Enums\Phase;
use App\Modules\Couriers\Jobs\TellOfAccount;
use App\Modules\Couriers\Models\CourierAccount;
use App\Modules\Couriers\Models\Parcel;
use App\Support\Audit\AuditLog;
use Illuminate\Support\Facades\DB;

/** The shop's own keys at a courier. They come in once and are never shown again. */
final class SaveAccount
{
    public function __construct(private readonly CourierDesk $desk, private readonly AuditLog $audit) {}

    /**
     * Keys are kept only after the courier has accepted them.
     *
     * @param  array<string, string>  $keys
     * @return list<array{id: string, name: string}> pickup places to choose from
     *
     * @throws CourierFailed
     */
    public function keys(CourierName $courier, #[\SensitiveParameter] array $keys): array
    {
        $door = bin2hex(random_bytes(20));
        $tried = new CourierAccount([
            'courier' => $courier, 'keys' => $keys, 'key_end' => mb_substr((string) $keys[$courier->asksFor()[0]], -4),
            'state' => 'ready', 'door' => $door, 'door_hash' => hash('sha256', $door), 'door_secret' => bin2hex(random_bytes(20)),
        ]);
        $places = $this->desk->for($courier)->check($tried);
        $this->mustKnowOurParcels($courier, $tried);

        DB::transaction(function () use ($courier, $tried, $places): void {
            $kept = CourierAccount::query()->where('courier', $courier)->lockForUpdate()->first();
            $only = count($places) === 1 ? $places[0] : null;

            if ($kept === null) {
                $tried->fill(['place' => $only['id'] ?? null, 'place_name' => $only['name'] ?? null, 'usual' => ! CourierAccount::query()->where('usual', true)->exists()])->save();
                $kept = $tried;
            } else {
                // The address the courier writes to stays, because the seller has set it there.
                $still = collect($places)->firstWhere('id', $kept->place) ?? $only;
                $kept->update(['keys' => $tried->keys, 'key_end' => $tried->key_end, 'state' => 'ready', 'keys_at' => now(), 'place' => $still['id'] ?? null, 'place_name' => $still['name'] ?? null]);
                // What waited while the keys were wrong is asked about again now.
                Parcel::query()->alive()->where('account_id', $kept->id)->where('state', '<>', 'booking')->whereNotNull('next_ask_at')->update(['next_ask_at' => now()]);
            }
            $this->audit->write('courier.keys_saved', $kept, null, ['courier' => $courier->value, 'key_end' => $kept->key_end]);
            TellOfAccount::dispatch($kept->shop_id, $courier, $kept->key_end);
        });

        return $places;
    }

    /**
     * Keys may change while parcels are out, the account may not: nobody could ask about
     * them any more. The newest three are enough to tell, one alone may have been deleted there.
     *
     * @throws CourierFailed
     */
    private function mustKnowOurParcels(CourierName $courier, CourierAccount $tried): void
    {
        $out = Parcel::query()->away()->where('phase', '<>', Phase::Unknown)->with('order')
            // Without their number it can be asked about by our own name for it, where that works.
            ->when(! $courier->findsByRef(), fn ($query) => $query->whereNotNull('outside_id'))
            ->whereIn('account_id', CourierAccount::query()->where('courier', $courier)->select('id'))->orderByDesc('id')->limit(3)->get();
        foreach ($out as $parcel) {
            try {
                if ($this->desk->for($courier)->ask($tried, $parcel) !== null) {
                    return;
                }
            } catch (CourierFailed $e) {
                if ($e->why !== 'refused') {
                    throw $e;
                }
            }
        }

        if ($out->isNotEmpty()) {
            throw new CourierFailed('other');
        }
    }

    /** @throws CourierFailed */
    public function place(CourierAccount $account, string $id): bool
    {
        $place = collect($this->desk->for($account->courier)->check($account))->firstWhere('id', $id);
        if ($place === null) {
            return false;
        }
        $account->update(['place' => $place['id'], 'place_name' => $place['name']]);
        $this->audit->write('courier.place_chosen', $account, null, ['place' => $place['id']]);

        return true;
    }

    public function makeUsual(CourierAccount $account): void
    {
        DB::transaction(function () use ($account): void {
            $was = CourierAccount::query()->lockForUpdate()->get()->firstWhere('usual', true);
            if ($was?->id === $account->id) {
                return;
            }
            $was?->update(['usual' => false]);
            $account->refresh()->update(['usual' => true]);
            $this->audit->write('courier.usual', $account, $was === null ? null : ['courier' => $was->courier->value], ['courier' => $account->courier->value, 'key_end' => $account->key_end]);
            TellOfAccount::dispatch($account->shop_id, $account->courier, $account->key_end);
        });
    }

    /** Refused while a parcel is out there: nobody could ask about it any more. */
    public function forget(CourierAccount $account): bool
    {
        return DB::transaction(function () use ($account): bool {
            $account = CourierAccount::query()->lockForUpdate()->findOrFail($account->id);
            $parcels = Parcel::query()->where('account_id', $account->id);
            if ($parcels->clone()->alive()->whereNotIn('phase', ['delivered', 'part', 'back'])->exists()) {
                return false;
            }
            $this->audit->write('courier.keys_removed', $account, ['courier' => $account->courier->value, 'key_end' => $account->key_end], null);
            // The parcels of the past still belong to it, so only the keys go.
            $parcels->exists() ? $account->update(['keys' => [], 'key_end' => '', 'state' => 'refused', 'usual' => false]) : $account->delete();

            return true;
        });
    }
}
