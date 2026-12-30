<?php

namespace App\Modules\Couriers\Http;

use App\Http\Controllers\Controller;
use App\Modules\Couriers\Actions\SaveAccount;
use App\Modules\Couriers\CourierDesk;
use App\Modules\Couriers\CourierFailed;
use App\Modules\Couriers\Enums\CourierName;
use App\Modules\Couriers\Models\CourierAccount;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Shops\Models\Shop;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The shop's own accounts at the couriers. */
final class AccountController extends Controller
{
    public function index(Shop $shop, CourierDesk $desk, Request $request): Response
    {
        $kept = CourierAccount::query()->get()->keyBy(fn (CourierAccount $account) => $account->courier->value);
        $last = Parcel::query()->whereNotNull('account_id')->toBase()->groupBy('account_id')->selectRaw('account_id, max(created_at) as at')->pluck('at', 'account_id');

        return Inertia::render('couriers/accounts', [
            'couriers' => array_map(function (CourierName $name) use ($kept, $last): array {
                $account = $kept[$name->value] ?? null;

                return [
                    'key' => $name->value, 'name' => $name->label(), 'asks' => $name->asksFor(),
                    'account' => $account === null ? null : [
                        'id' => $account->id, 'end' => $account->key_end, 'ready' => $account->state === 'ready', 'usual' => $account->usual,
                        'needs_place' => $name->needsPlace(), 'place' => $account->place_name,
                        'last' => isset($last[$account->id]) ? now()->parse($last[$account->id])->toIso8601String() : null,
                        'heard' => $account->heard_at?->toIso8601String(),
                        // Both are typed into the courier's panel, so whoever may change the keys can read them.
                        'door' => route('courier.door', $account->door), 'secret' => $name === CourierName::Redx ? null : $account->door_secret,
                    ],
                ];
            }, $desk->offered()),
            'places' => $request->session()->get('places'),
        ]);
    }

    public function save(Request $request, Shop $shop, string $courier, SaveAccount $save): RedirectResponse
    {
        $name = $this->name($courier);
        // Everything secret is under "keys", which is never kept in a session or a log.
        $keys = $request->validate([
            'keys' => ['required', 'array:'.implode(',', $name->asksFor())],
            ...array_fill_keys(array_map(fn (string $key) => "keys.$key", $name->asksFor()), ['required', 'string', 'max:2000']),
        ])['keys'];

        $places = $this->asking(fn () => $save->keys($name, $keys), 'keys.'.$name->asksFor()[0]);

        return back()->with('note', __('couriers.connected', ['courier' => $name->label()]))->with('places', count($places) > 1 ? ['courier' => $name->value, 'rows' => $places] : null);
    }

    /** The pickup places are asked from the courier each time, so a new one can be chosen the same day. */
    public function places(Shop $shop, string $courier, CourierDesk $desk): RedirectResponse
    {
        $account = $this->account($courier);
        $places = $this->asking(fn () => $desk->for($account->courier)->check($account), 'place');
        if ($places === []) {
            throw ValidationException::withMessages(['place' => __('couriers.no_places', ['courier' => $account->courier->label()])]);
        }

        return back()->with('places', ['courier' => $account->courier->value, 'rows' => $places]);
    }

    public function place(Request $request, Shop $shop, string $courier, SaveAccount $save): RedirectResponse
    {
        $id = $request->validate(['place' => ['required', 'string', 'max:40']])['place'];
        $account = $this->account($courier);
        if (! $this->asking(fn () => $save->place($account, $id), 'place')) {
            throw ValidationException::withMessages(['place' => __('couriers.no_place')]);
        }

        return back()->with('note', __('seller.saved'));
    }

    public function usual(Shop $shop, string $courier, SaveAccount $save): RedirectResponse
    {
        $save->makeUsual($this->account($courier));

        return back()->with('note', __('seller.saved'));
    }

    public function forget(Shop $shop, string $courier, SaveAccount $save): RedirectResponse
    {
        if (! $save->forget($this->account($courier))) {
            throw ValidationException::withMessages(['forget' => __('couriers.still_out')]);
        }

        return back()->with('note', __('couriers.keys_gone'));
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    private function asking(\Closure $work, string $field): mixed
    {
        try {
            return $work();
        } catch (CourierFailed $e) {
            throw ValidationException::withMessages([$field => __("couriers.failed.$e->why")]);
        }
    }

    private function name(string $courier): CourierName
    {
        $name = CourierName::tryFrom($courier);
        abort_if($name === null || ! in_array($name, app(CourierDesk::class)->offered(), true), 404);

        return $name;
    }

    private function account(string $courier): CourierAccount
    {
        return CourierAccount::query()->where('courier', $this->name($courier))->firstOrFail();
    }
}
