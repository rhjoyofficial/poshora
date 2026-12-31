<?php

namespace App\Modules\Plans\Http;

use App\Http\Controllers\Controller;
use App\Modules\Payments\Actions\BeginPay;
use App\Modules\Payments\Actions\FinishPay;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Payments\Outside\PracticePay;
use App\Modules\Payments\PayRefused;
use App\Modules\Plans\ForBill;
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
            'plans' => DB::table('plans')->orderBy('sort')->get(['code', 'price', 'orders']),
            // How long each choice would run, worked out by the same rule that counts when it is paid.
            'terms' => DB::select('select p.code, m.months, t.from_day, t.until_day, t.carried from plans p, unnest(?::int[]) m(months), lateral plan_terms(p.code, m.months) t where p.price > 0', ['{'.implode(',', self::MONTHS).'}']),
            'ready' => Ours::ready(),
            'open' => $open === null ? null : ['amount' => $open->amount, 'asks' => $open->next_ask_at !== null],
            'bills' => Bill::query()->where('state', 'paid')->orderByDesc('id')->limit(60)->get()->map(fn (Bill $bill) => [
                'id' => $bill->id, 'number' => $bill->number, 'plan' => $bill->plan, 'amount' => $bill->amount + $bill->vat, 'from' => $bill->from_day, 'until' => $bill->until_day,
            ]),
        ]);
    }

    public function pay(Request $request, Shop $shop, BeginPay $begin): Response
    {
        $data = $request->validate([
            'key' => ['required', 'uuid'], 'plan' => ['required', 'string', Rule::in(DB::table('plans')->where('price', '>', 0)->pluck('code'))],
            'months' => ['required', 'integer', Rule::in(self::MONTHS)], 'seen' => ['required', 'integer'],
        ]);
        $key = strtolower($data['key']);
        if ((int) DB::table('plans')->where('code', $data['plan'])->value('price') * (int) $data['months'] !== (int) $data['seen']) {
            throw ValidationException::withMessages(['plan' => __('plans.changed')]);
        }
        // A no of the database would end the transaction, so a second press waits for the first one.
        $bill = DB::transaction(function () use ($key, $data): Bill {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["bill $key"]);

            return Bill::query()->where('once_key', $key)->first() ?? Bill::query()->create(['once_key' => $key, 'plan' => $data['plan'], 'months' => (int) $data['months']])->refresh();
        });

        // The form was used for something else before.
        if ($bill->amount + $bill->vat !== (int) $data['seen'] || $bill->plan !== $data['plan'] || $bill->months !== (int) $data['months']) {
            throw ValidationException::withMessages(['plan' => __('plans.changed')]);
        }

        try {
            $try = $begin(new ForBill($bill->id), $bill->amount + $bill->vat, $key, fn (string $invoice) => route('plan.back', [$shop, $invoice]));
        } catch (PayRefused $e) {
            throw ValidationException::withMessages(['plan' => __('plans.refused.'.(in_array($e->why, ['open', 'many', 'off', 'away'], true) ? $e->why : 'changed'))]);
        }

        // Their page is another website, so the browser goes there as a whole.
        return Inertia::location((string) $try->link);
    }

    /** What stands in this address is no proof of anything. It only says when to ask. */
    public function back(Request $request, Shop $shop, string $invoice, FinishPay $finish): RedirectResponse
    {
        $try = PayTry::query()->whereNotNull('bill_id')->where('invoice', $invoice)->firstOrFail();
        $theirs = Typed::text($request, 'paymentID');
        $try = $theirs === '' || $theirs === $try->payment_id ? $finish($try, Typed::text($request, 'status') === 'success') : $try;

        return to_route('plan', $shop)->with('note', match (true) {
            $try->placed_at !== null => __('plans.paid'),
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
                ...$one->only(['number', 'to_name', 'plan', 'months', 'price', 'amount', 'vat', 'carried']), 'from' => $one->from_day, 'until' => $one->until_day,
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
