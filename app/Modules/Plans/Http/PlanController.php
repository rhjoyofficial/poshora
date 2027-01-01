<?php

namespace App\Modules\Plans\Http;

use App\Http\Controllers\Controller;
use App\Modules\Names\Models\BoughtName;
use App\Modules\Payments\Actions\FinishPay;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Payments\Outside\PracticePay;
use App\Modules\Payments\PayRefused;
use App\Modules\Plans\Actions\OpenBill;
use App\Modules\Plans\Models\Bill;
use App\Modules\Plans\Ours;
use App\Modules\Plans\Room;
use App\Modules\Shops\Models\Shop;
use App\Support\Typed;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as Page;
use Symfony\Component\HttpFoundation\Response;

/** The plan of the shop and what it pays us. For the owner alone. */
final class PlanController extends Controller
{
    public const MONTHS = [1, 3, 6, 12];

    public function show(): Page
    {
        $room = Room::now();
        $open = PayTry::query()->whereNotNull('bill_id')->whereIn('state', ['paying', 'unsure'])->first();

        return Inertia::render('plans/index', [
            'now' => ['plan' => $room->plan, 'used' => $room->used, 'most' => $room->most, 'until' => $room->untilDay, 'state' => $room->state(), 'stops' => $room->stopsAt()?->toIso8601String()],
            'together' => $room->shops > 1 ? Shop::query()->whereRaw('id in (select plan_pool(?))', [now()->toIso8601String()])->orderBy('name')->pluck('name') : [],
            'plans' => DB::table('plans')->orderBy('sort')->get(['code', 'price', 'orders']),
            // How long each choice would run, worked out by the same rule that counts when it is paid.
            'terms' => DB::select('select p.code, m.months, t.from_day, t.until_day, t.carried from plans p, unnest(?::int[]) m(months), lateral plan_terms(p.code, m.months) t where p.price > 0', ['{'.implode(',', self::MONTHS).'}']),
            'ready' => Ours::ready(),
            'open' => $open === null ? null : ['amount' => $open->amount, 'asks' => $open->next_ask_at !== null],
            'bills' => Bill::query()->where('state', 'paid')->where('what', 'plan')->orderByDesc('id')->limit(60)->get()->map(fn (Bill $bill) => [
                'id' => $bill->id, 'number' => $bill->number, 'plan' => $bill->plan, 'amount' => $bill->amount + $bill->vat, 'from' => $bill->from_day, 'until' => $bill->until_day,
            ]),
        ]);
    }

    public function pay(Request $request, Shop $shop, OpenBill $open): Response
    {
        $data = $request->validate([
            'key' => ['required', 'uuid'], 'plan' => ['required', 'string', Rule::in(DB::table('plans')->where('price', '>', 0)->pluck('code'))],
            'months' => ['required', 'integer', Rule::in(self::MONTHS)], 'seen' => ['required', 'integer'],
        ]);
        if ((int) DB::table('plans')->where('code', $data['plan'])->value('price') * (int) $data['months'] !== (int) $data['seen']) {
            throw ValidationException::withMessages(['plan' => __('plans.changed')]);
        }
        try {
            // Their page is another website, so the browser goes there as a whole.
            return Inertia::location($open($shop, ['plan' => $data['plan'], 'months' => (int) $data['months']], (int) $data['seen'], strtolower($data['key'])));
        } catch (PayRefused $e) {
            throw ValidationException::withMessages(['plan' => OpenBill::why($e)]);
        }
    }

    /** What stands in this address is no proof of anything. It only says when to ask. */
    public function back(Request $request, Shop $shop, string $invoice, FinishPay $finish): RedirectResponse
    {
        $try = PayTry::query()->whereNotNull('bill_id')->where('invoice', $invoice)->firstOrFail();
        $theirs = Typed::text($request, 'paymentID');
        $try = $theirs === '' || $theirs === $try->payment_id ? $finish($try, Typed::text($request, 'status') === 'success') : $try;

        [$page, $paid] = match (Bill::query()->whereKey($try->bill_id)->value('what')) {
            'balance' => ['balance', 'plans.paid_in'],
            'name' => ['domain', 'domains.name_paid'],
            'renew' => ['domain', 'domains.year_paid'],
            default => ['plan', 'plans.paid'],
        };

        // A name can be gone in the very moment of paying. Then the money stands in the balance.
        // A year can be paid twice from two pages.
        $missed = $page === 'domain' && DB::table('wallet_moves')->where('bill_id', $try->bill_id)->where('kind', 'paid_in')->exists();

        return to_route($page, $shop)->with('note', match (true) {
            $missed => __($paid === 'domains.year_paid' && BoughtName::mine()->where('state', 'ours')->exists() ? 'domains.year_twice' : 'domains.missed', ['name' => Bill::query()->whereKey($try->bill_id)->value('name')]),
            $try->placed_at !== null => __($paid),
            in_array($try->state, ['paying', 'unsure', 'paid'], true) => null,
            $try->state === 'made' => __('plans.left'),
            default => __('plans.not_paid'),
        });
    }

    public function bill(Shop $shop, int $bill): Page
    {
        $one = Bill::query()->where('state', 'paid')->findOrFail($bill);

        return Inertia::render('plans/bill', [
            'bill' => [
                ...$one->only(['what', 'name', 'number', 'to_name', 'plan', 'months', 'price', 'amount', 'vat', 'carried']), 'from' => $one->from_day, 'until' => $one->until_day,
                'paid_at' => $one->paid_at?->toIso8601String(), 'trx' => PayTry::query()->whereKey($one->try_id)->value('trx_id'),
            ],
            'company' => config('poshora.company'),
        ]);
    }

    public function practice(string $id): Page
    {
        return Inertia::render('plans/practice', ['amount' => $this->kept($id)['amount'], 'id' => $id, 'ends' => [...PracticePay::ENDS, 'leave']]);
    }

    public function practiced(Request $request, string $id): Response
    {
        $kept = $this->kept($id);
        $end = Typed::text($request, 'end');
        if (in_array($end, PracticePay::ENDS, true)) {
            PracticePay::put($id, ['end' => $end] + $kept);
        }

        return Inertia::location($kept['back'].'?'.http_build_query(['paymentID' => $id, 'status' => $end === 'leave' ? 'cancel' : 'success']));
    }

    /** @return array{invoice: string, amount: int, back: string, end: string|null, given: array<string, int>} */
    private function kept(string $id): array
    {
        abort_if(config('poshora.pay.driver') !== 'practice' || app()->isProduction(), 404);

        return PracticePay::kept($id) ?? abort(404);
    }
}
