<?php

namespace App\Modules\Payments\Http;

use App\Http\Controllers\Controller;
use App\Modules\Payments\Actions\DecideClaim;
use App\Modules\Payments\Models\PayClaim;
use App\Modules\Payments\PayRefused;
use App\Modules\Shops\Models\Shop;
use App\Support\Money;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** The shop says whether the money that a buyer sent is there. */
final class ClaimController extends Controller
{
    public function yes(Request $request, Shop $shop, int $order, int $claim, DecideClaim $decide): RedirectResponse
    {
        $this->find($order, $claim);
        $came = Money::read($request->validate(['came' => ['required', 'string', 'max:20']])['came']);
        if ($came === null || $came < 1) {
            throw ValidationException::withMessages(['came' => __('products.money_wrong')]);
        }
        $over = $this->tell(fn () => $decide->yes($claim, $came), 'came');

        return back()->with('note', $over > 0 ? __('payments.claim.over', ['amount' => Money::show((int) $over)]) : __('payments.claim.yes'));
    }

    public function no(Request $request, Shop $shop, int $order, int $claim, DecideClaim $decide): RedirectResponse
    {
        $this->find($order, $claim);
        $reason = $request->validate(['reason' => ['required', Rule::in(PayClaim::REASONS)]])['reason'];
        $this->tell(fn () => $decide->no($claim, $reason), 'reason');

        return back()->with('note', __("payments.claim.$reason"));
    }

    private function find(int $order, int $claim): void
    {
        PayClaim::query()->where('order_id', $order)->whereKey($claim)->existsOr(fn () => abort(404));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function tell(callable $work, string $field): mixed
    {
        try {
            return $work();
        } catch (PayRefused $e) {
            throw ValidationException::withMessages([$field => __(match ($e->why) {
                'decided' => 'payments.moved_on',
                'used' => 'payments.claim.used',
                default => 'payments.claim.full',
            })]);
        }
    }
}
