<?php

namespace App\Modules\Shopfront\Http;

use App\Http\Controllers\Controller;
use App\Modules\Calls\Contracts\PhoneCompany;
use App\Modules\Payments\Models\PayAccount;
use App\Modules\Payments\Models\PayNumber;
use App\Modules\Shopfront\Actions\SwitchShop;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Models\Shop;
use App\Modules\Woo\Models\WooShop;
use App\Support\Audit\AuditLog;
use App\Support\Money;
use App\Support\Phone;
use App\Support\Stamp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** What buyers may see of the seller, and what delivery costs. */
final class SettingsController extends Controller
{
    private const FIELDS = [
        'phone', 'email', 'address', 'hours', 'licence', 'show_phone', 'show_email', 'show_address', 'show_hours', 'show_licence',
        'delivery_dhaka', 'delivery_outside', 'free_from', 'keep_unfinished',
        'advance_on', 'advance_under', 'advance_after', 'ahead', 'ahead_amount', 'bill_foot', 'return_days',
    ];

    private const MONEY = ['delivery_dhaka', 'delivery_outside', 'free_from'];

    /** The most a delivery may cost: 10,000 taka, as in the database. */
    private const MOST_DELIVERY = 1_000_000;

    public function show(Shop $shop): Response
    {
        $front = ShopFront::mine();
        $values = ['seen' => Stamp::of($front, self::FIELDS), 'keep_unfinished' => $front->keep_unfinished,
            'advance_on' => $front->advance_on, 'advance_under' => (string) $front->advance_under, 'advance_after' => (string) $front->advance_after, 'bill_foot' => (string) $front->bill_foot,
            'return_days' => (string) $front->return_days, 'ahead' => $front->ahead,
            'ahead_amount' => $front->ahead_amount === null ? '' : ($front->ahead === 'sum' ? Money::show($front->ahead_amount) : (string) $front->ahead_amount)];

        foreach (ShopFront::CONTACTS as $name) {
            $value = $front->getAttribute($name);
            $values[$name] = $name === 'phone' ? Phone::local($value) : (string) $value;
            $values["show_$name"] = $front->getAttribute("show_$name");
        }
        foreach (self::MONEY as $name) {
            $value = $front->getAttribute($name);
            $values[$name] = $value === null ? '' : Money::show($value);
        }

        return Inertia::render('shopfront/settings', ['calls' => app(PhoneCompany::class)->isThere(), 'woo' => WooShop::isOffered(), 'values' => $values, 'can_pay' => PayNumber::open()->exists() || PayAccount::current()->where('state', 'ready')->exists()]);
    }

    public function save(Request $request, Shop $shop, AuditLog $audit): RedirectResponse
    {
        $new = $this->read($request);

        DB::transaction(function () use ($request, $shop, $new, $audit): void {
            $front = ShopFront::query()->lockForUpdate()->firstOrFail();
            Stamp::check($front, self::FIELDS, $request->input('seen'));

            // An open shop without a delivery charge could not take one order.
            if ($new['delivery_dhaka'] === null && $front->sells && Shop::query()->whereKey($shop->id)->value('status') === 'live') {
                throw ValidationException::withMessages(['delivery_dhaka' => __('seller.delivery_needed')]);
            }

            $before = $front->only(self::FIELDS);
            $front->fill($new);
            $changed = array_keys($front->getDirty());
            $front->save();

            if ($changed !== []) {
                // The log says which contact changed, not the phone or address itself.
                $told = array_diff($changed, ShopFront::CONTACTS);
                $audit->write('settings.changed', $front, array_intersect_key($before, array_flip($told)), [
                    ...$front->only($told), 'fields' => $changed,
                ]);
            }
        });

        return back()->with('note', __('seller.saved'));
    }

    public function open(Shop $shop, SwitchShop $switch): RedirectResponse
    {
        return $switch->open($shop) ? back()->with('note', __('seller.opened')) : back();
    }

    public function pause(Shop $shop, SwitchShop $switch): RedirectResponse
    {
        return $switch->pause($shop) ? back()->with('note', __('seller.paused')) : back();
    }

    /** @return array<string, mixed> */
    private function read(Request $request): array
    {
        $rules = [
            'phone' => ['nullable', 'string', 'max:30'], 'email' => ['nullable', 'string', 'email', 'max:160'], 'address' => ['nullable', 'string', 'max:160'],
            'hours' => ['nullable', 'string', 'max:60'], 'licence' => ['nullable', 'string', 'max:60'], 'keep_unfinished' => ['required', 'boolean'],
            'advance_on' => ['required', 'boolean'], 'advance_under' => ['required', 'string', 'max:6'], 'advance_after' => ['required', 'string', 'max:6'], 'bill_foot' => ['nullable', 'string', 'max:120'],
            'return_days' => ['nullable', 'string', 'max:6'], 'ahead' => ['required', Rule::in(ShopFront::AHEAD)], 'ahead_amount' => ['nullable', 'string', 'max:20'],
            ...array_fill_keys(self::MONEY, ['nullable', 'string', 'max:20']),
            ...array_fill_keys(array_map(fn (string $name) => "show_$name", ShopFront::CONTACTS), ['required', 'boolean']),
        ];
        $names = [];
        foreach (ShopFront::CONTACTS as $name) {
            $names[$name] = __("ui.contact.$name");
        }

        $check = Validator::make($request->all(), $rules, attributes: $names);
        $typed = $check->validate();
        $new = [];

        foreach (ShopFront::CONTACTS as $name) {
            $value = $typed[$name] ?? null;
            $kept = $name === 'phone' && $value !== null ? Phone::normalise($value) : $value;
            $new[$name] = $kept;
            $new["show_$name"] = (bool) $typed["show_$name"];

            if ($value !== null && $kept === null) {
                $check->errors()->add($name, __('auth.phone_wrong'));
            } elseif ($value === null && $new["show_$name"]) {
                $check->errors()->add($name, __('seller.nothing_to_show'));
            }
        }
        foreach (self::MONEY as $name) {
            $value = $typed[$name] ?? null;
            $new[$name] = $value === null ? null : Money::read($value);

            if ($value !== null && $new[$name] === null) {
                $check->errors()->add($name, __('products.money_wrong'));
            } elseif ($name === 'free_from' ? $new[$name] === 0 : $new[$name] > self::MOST_DELIVERY) {
                $check->errors()->add($name, __($name === 'free_from' ? 'seller.free_zero' : 'seller.delivery_most'));
            }
        }
        $new['ahead'] = $typed['ahead'];
        $new['ahead_amount'] = match ($typed['ahead']) {
            'sum' => Money::read($typed['ahead_amount'] ?? null),
            'percent' => preg_match('/^([1-9]\d?)%?$/D', trim(Phone::latinDigits((string) ($typed['ahead_amount'] ?? ''))), $found) === 1 ? (int) $found[1] : null,
            default => null,
        };
        if ($typed['ahead'] === 'percent' && $new['ahead_amount'] === null) {
            $check->errors()->add('ahead_amount', __('seller.ahead_percent'));
        } elseif ($typed['ahead'] === 'sum' && ($new['ahead_amount'] < 100 || $new['ahead_amount'] > 100_000_000 || $new['ahead_amount'] % 100 !== 0)) {
            $check->errors()->add('ahead_amount', __('seller.ahead_sum'));
        }
        foreach ([['delivery_dhaka', 'delivery_outside'], ['delivery_outside', 'delivery_dhaka']] as [$one, $other]) {
            if (($typed[$one] ?? null) === null && ($typed[$other] ?? null) !== null) {
                $check->errors()->add($one, __('seller.both_charges'));
            }
        }

        foreach (['advance_under' => [1, 100], 'advance_after' => [1, 50], 'return_days' => [0, 60]] as $name => [$least, $most]) {
            // An empty number of days means the same as none.
            $number = Phone::latinDigits($typed[$name] ?? '0');
            $new[$name] = preg_match('/^\d{1,3}$/D', $number) === 1 && (int) $number >= $least && (int) $number <= $most ? (int) $number : null;
            if ($new[$name] === null) {
                $check->errors()->add($name, __('seller.number_to', ['least' => $least, 'most' => $most]));
            }
        }

        if ($check->errors()->isNotEmpty()) {
            throw ValidationException::withMessages($check->errors()->toArray());
        }

        return [...$new, 'keep_unfinished' => (bool) $typed['keep_unfinished'], 'advance_on' => (bool) $typed['advance_on'], 'bill_foot' => $typed['bill_foot'] ?? null];
    }
}
