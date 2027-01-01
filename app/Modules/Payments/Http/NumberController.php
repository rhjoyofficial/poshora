<?php

namespace App\Modules\Payments\Http;

use App\Http\Controllers\Controller;
use App\Modules\Payments\Actions\SaveNumber;
use App\Modules\Payments\Models\PayNumber;
use App\Modules\Payments\Trx;
use App\Modules\Shops\Models\Shop;
use App\Support\Phone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** The seller's own numbers, one for each wallet, and a bank account. */
final class NumberController extends Controller
{
    public function edit(Shop $shop, string $how): Response
    {
        $now = PayNumber::query()->where('how', $how)->first();

        return Inertia::render('payments/number', ['how' => $how, 'kinds' => PayNumber::KINDS, 'values' => [
            'kind' => $now->kind ?? 'personal', 'number' => (string) $now?->number, 'holder' => (string) $now?->holder, 'bank' => (string) $now?->bank,
            'branch' => (string) $now?->branch, 'routing' => (string) $now?->routing, 'charge' => $now === null || $now->charge === 0 ? '' : self::percent($now->charge), 'is_on' => $now->is_on ?? true,
        ]]);
    }

    public function save(Request $request, Shop $shop, string $how, SaveNumber $save): RedirectResponse
    {
        $bank = $how === 'bank';
        $need = $bank ? 'required' : 'nullable';
        $check = Validator::make($request->all(), [
            'kind' => [$bank ? 'nullable' : 'required', Rule::in(PayNumber::KINDS)], 'number' => ['required', 'string', 'max:30'], 'is_on' => ['required', 'boolean'],
            'charge' => ['nullable', 'string', 'max:6'], 'holder' => [$need, 'string', 'max:80'], 'bank' => [$need, 'string', 'max:80'], 'branch' => ['nullable', 'string', 'max:80'], 'routing' => ['nullable', 'string', 'max:20'],
        ], attributes: ['number' => __('ui.pay.number.'.($bank ? 'account' : 'number')), 'holder' => __('ui.pay.number.holder'), 'bank' => __('ui.pay.number.bank')]);
        $typed = $check->validate();

        $digits = Phone::latinDigits((string) $typed['number']);
        $number = $bank ? (string) preg_replace('/[\s-]+/', '', $digits) : (string) Trx::wallet($how, $digits);
        $routing = (string) preg_replace('/\D+/', '', Phone::latinDigits((string) ($typed['routing'] ?? '')));
        $charge = self::hundredths((string) ($typed['charge'] ?? ''));
        $wrong = array_filter([
            'number' => $number === '' || ($bank && preg_match('/^\d{8,20}$/D', $number) !== 1) ? __($bank ? 'payments.number.account_wrong' : 'auth.phone_wrong') : '',
            'routing' => $routing !== '' && strlen($routing) !== 9 ? __('payments.number.routing_wrong') : '',
            'charge' => $charge === null ? __('payments.number.charge_wrong') : '',
        ]);
        $check->after(fn ($made) => array_walk($wrong, fn (string $text, string $field) => $made->errors()->add($field, $text)))->validate();

        $save($shop, $how, [
            'kind' => $bank ? null : (string) $typed['kind'], 'number' => $number, 'holder' => $typed['holder'] ?? null, 'charge' => (int) $charge, 'is_on' => (bool) $typed['is_on'],
            'bank' => $bank ? $typed['bank'] : null, 'branch' => $bank ? ($typed['branch'] ?? null) : null, 'routing' => $bank && $routing !== '' ? $routing : null,
        ]);

        return to_route('pay', $shop)->with('note', __('payments.number.saved'));
    }

    /** "1.85" percent as 185. Null when it is none, or more than the most. */
    private static function hundredths(string $typed): ?int
    {
        $text = str_replace([' ', '%'], '', Phone::latinDigits($typed));
        if ($text === '') {
            return 0;
        }
        if (preg_match('/^(\d)(?:\.(\d{1,2}))?$/D', $text, $found) !== 1) {
            return null;
        }
        $all = (int) $found[1] * 100 + (int) str_pad($found[2] ?? '', 2, '0');

        return $all > PayNumber::MOST_CHARGE ? null : $all;
    }

    public static function percent(int $hundredths): string
    {
        return rtrim(rtrim(number_format($hundredths / 100, 2, '.', ''), '0'), '.');
    }
}
