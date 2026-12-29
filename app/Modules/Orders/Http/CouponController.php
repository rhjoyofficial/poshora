<?php

namespace App\Modules\Orders\Http;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Http\ProductForm;
use App\Modules\Orders\Models\Coupon;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use App\Support\Day;
use App\Support\Money;
use App\Support\Phone;
use App\Support\Stamp;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class CouponController extends Controller
{
    private const FIELDS = ['code', 'kind', 'value', 'least_total', 'use_limit', 'starts_at', 'ends_at', 'active'];

    private const MOST_USES = 1_000_000;

    public function create(Shop $shop): Response
    {
        return Inertia::render('shopfront/coupon', ['coupon' => null]);
    }

    public function edit(Shop $shop, int $coupon): Response
    {
        $found = Coupon::query()->findOrFail($coupon);

        return Inertia::render('shopfront/coupon', ['coupon' => [
            'id' => $found->id, 'code' => $found->code, 'kind' => $found->kind, 'used' => $found->used,
            'value' => $found->kind === 'percent' ? (string) $found->value : Money::show($found->value),
            'least_total' => $found->least_total === 0 ? '' : Money::show($found->least_total),
            'use_limit' => (string) $found->use_limit,
            'first_day' => Day::first($found->starts_at), 'last_day' => Day::last($found->ends_at),
            'active' => $found->active, 'seen' => Stamp::of($found, self::FIELDS),
        ]]);
    }

    public function store(Request $request, Shop $shop, AuditLog $audit): RedirectResponse
    {
        $new = $this->read($request);

        return $this->done($this->once(fn () => DB::transaction(function () use ($new, $audit): Coupon {
            $coupon = Coupon::query()->create($new);
            $audit->write('coupon.added', $coupon, null, $coupon->only(self::FIELDS));

            return $coupon;
        })), $shop);
    }

    public function update(Request $request, Shop $shop, int $coupon, AuditLog $audit): RedirectResponse
    {
        $new = $this->read($request);

        return $this->done($this->once(fn () => DB::transaction(function () use ($request, $coupon, $new, $audit): Coupon {
            // A buyer who uses the coupon now waits, so "used" cannot pass the new limit.
            $found = Coupon::query()->lockForUpdate()->findOrFail($coupon);
            Stamp::check($found, self::FIELDS, $request->input('seen'));

            if ($new['use_limit'] !== null && $new['use_limit'] < $found->used) {
                throw ValidationException::withMessages(['use_limit' => __('seller.limit_under_used', ['used' => $found->used])]);
            }

            $before = $found->only(self::FIELDS);
            $found->fill($new);
            $changed = array_keys($found->getDirty());
            $found->save();
            $changed !== [] && $audit->write('coupon.changed', $found, array_intersect_key($before, array_flip($changed)), $found->only($changed));

            return $found;
        })), $shop);
    }

    private function done(Coupon $coupon, Shop $shop): RedirectResponse
    {
        return redirect()->route('offers', $shop)->with('note', __('products.saved', ['name' => $coupon->code]));
    }

    /**
     * @param  callable(): Coupon  $save
     */
    private function once(callable $save): Coupon
    {
        try {
            return $save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['code' => __('seller.code_taken')]);
        }
    }

    /** @return array{code: string, kind: string, value: int, least_total: int, use_limit: int|null, starts_at: Carbon|null, ends_at: Carbon|null, active: bool} */
    private function read(Request $request): array
    {
        $check = Validator::make($request->all(), [
            'code' => ['required', 'string', 'max:30'], 'kind' => ['required', 'string', 'in:taka,percent'],
            'value' => ['required', 'string', 'max:20'], 'least_total' => ['nullable', 'string', 'max:20'], 'use_limit' => ['nullable', 'string', 'max:20'],
            'first_day' => ['nullable', 'string', 'max:10'], 'last_day' => ['nullable', 'string', 'max:10'], 'active' => ['required', 'boolean'],
        ], attributes: ['code' => __('ui.coupon_code'), 'value' => __('ui.coupon_value')]);
        $typed = $check->validate();
        $wrong = $check->errors();

        // Written the way the checkout reads what a buyer types.
        $code = strtoupper(str_replace(' ', '', Phone::latinDigits($typed['code'])));
        $percent = $typed['kind'] === 'percent';
        $value = $percent ? ProductForm::pieces(rtrim($typed['value'], '% ')) : Money::read($typed['value']);
        $least = isset($typed['least_total']) ? Money::read($typed['least_total']) : 0;
        $limit = isset($typed['use_limit']) ? ProductForm::pieces($typed['use_limit']) : null;
        $starts = Day::start($typed['first_day'] ?? null);
        $ends = Day::end($typed['last_day'] ?? null);

        if (preg_match('/^[A-Z0-9]{3,20}$/D', $code) !== 1) {
            $wrong->add('code', __('seller.code_shape'));
        }
        if ($percent ? $value === null || $value < 1 || $value > 100 : $value === null || $value < 100) {
            $wrong->add('value', __($percent ? 'seller.percent_wrong' : 'seller.off_wrong'));
        }
        if ($least === null) {
            $wrong->add('least_total', __('products.money_wrong'));
        } elseif (! $percent && $value !== null && $least > 0 && $least < $value) {
            $wrong->add('least_total', __('seller.least_under_off'));
        }
        if (isset($typed['use_limit']) && ($limit === null || $limit < 1 || $limit > self::MOST_USES)) {
            $wrong->add('use_limit', __('products.pieces_wrong'));
        }
        if (isset($typed['first_day']) && $starts === null) {
            $wrong->add('first_day', __('seller.day_wrong'));
        }
        if (isset($typed['last_day']) && $ends === null) {
            $wrong->add('last_day', __('seller.day_wrong'));
        } elseif ($starts !== null && $ends !== null && $starts >= $ends) {
            $wrong->add('last_day', __('seller.days_turned'));
        }

        if ($wrong->isNotEmpty()) {
            throw ValidationException::withMessages($wrong->toArray());
        }

        return [
            'code' => $code, 'kind' => $typed['kind'], 'value' => (int) $value, 'least_total' => (int) $least,
            'use_limit' => $limit, 'starts_at' => $starts, 'ends_at' => $ends, 'active' => (bool) $typed['active'],
        ];
    }
}
