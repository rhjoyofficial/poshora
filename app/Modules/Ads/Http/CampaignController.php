<?php

namespace App\Modules\Ads\Http;

use App\Http\Controllers\Controller;
use App\Modules\Ads\Actions\KeepSpend;
use App\Modules\Ads\FromAd;
use App\Modules\Ads\Models\Campaign;
use App\Modules\Ads\Models\SpendAccount;
use App\Modules\Buying\Http\BuyingInput;
use App\Modules\Orders\Actions\History;
use App\Modules\Orders\Http\OrderController;
use App\Modules\Orders\Models\Order;
use App\Modules\Profit\ByCampaign;
use App\Modules\Profit\Http\AccountsController;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Which ads bring money. For people who may see what goods cost. */
final class CampaignController extends Controller
{
    private const LONGEST = 92;

    public function show(Request $request, Shop $shop, ByCampaign $campaigns): Response
    {
        $in = AccountsController::period($request);
        $account = SpendAccount::query()->where('place', 'meta')->first();

        return Inertia::render('profit/ads', [
            ...AccountsController::frame($in), ...$campaigns->of($in), 'today' => BuyingInput::today(), 'lines' => FromAd::LINES, 'days' => FromAd::DAYS,
            'campaigns' => Campaign::query()->orderByDesc('id')->limit(200)->get(['id', 'name', 'place']),
            'mayConnect' => $request->attributes->get('member') instanceof Member && $request->attributes->get('member')->may(Permission::Settings),
            'account' => $account === null ? null : ['code' => $account->code, 'key_end' => $account->key_end, 'rate' => rtrim(rtrim($account->rate, '0'), '.'), 'state' => $account->state, 'read_at' => $account->read_at?->toIso8601String()],
        ]);
    }

    /** What was spent, by hand. For several days together it is spread over them. */
    public function spend(Request $request, Shop $shop, KeepSpend $keep): RedirectResponse
    {
        $data = $request->validate([
            'campaign' => ['nullable', 'integer'], 'name' => ['nullable', 'string', 'max:120'], 'place' => ['nullable', Rule::in(Campaign::PLACES)],
            'from' => ['required', 'string', 'max:10'], 'to' => ['required', 'string', 'max:10'], 'amount' => ['required', 'string', 'max:20'],
        ]);
        [$from, $to] = [BuyingInput::day('from', $data['from']), BuyingInput::day('to', $data['to'])];
        if ($from > $to || Carbon::parse($from)->diffInDays(Carbon::parse($to)) >= self::LONGEST) {
            throw ValidationException::withMessages(['to' => __('ads.spend.days', ['most' => self::LONGEST])]);
        }
        $amount = Money::read($data['amount']) ?? throw ValidationException::withMessages(['amount' => __('products.money_wrong')]);
        $name = trim($data['name'] ?? '');
        if (! isset($data['campaign']) && $name === '') {
            throw ValidationException::withMessages(['name' => __('ads.spend.name')]);
        }

        DB::transaction(function () use ($data, $name, $keep, $from, $to, $amount): void {
            $campaign = isset($data['campaign']) ? Campaign::query()->findOrFail((int) $data['campaign'])
                : Campaign::query()->whereNull('outside_id')->whereRaw('lower(name) = lower(?)', [$name])->first() ?? Campaign::query()->create(['place' => $data['place'] ?? 'other', 'name' => $name]);
            if (! $keep->type($campaign, $from, $to, $amount)) {
                throw ValidationException::withMessages(['amount' => __('ads.spend.read_already')]);
            }
        });

        return back()->with('note', __('ads.spend.saved'));
    }

    /** The account that tells the cost by itself. The key is never shown again. */
    public function connect(Request $request, Shop $shop, AuditLog $audit): RedirectResponse
    {
        $old = SpendAccount::query()->where('place', 'meta')->first();
        $data = $request->validate(['code' => ['required', 'string', 'max:40'], 'keys' => ['nullable', 'array'], 'keys.token' => [$old === null ? 'required' : 'nullable', 'string', 'max:600'], 'rate' => ['required', 'string', 'max:12']], ['keys.token.required' => __('ads.spend.key')]);
        // People copy it as "act_123".
        $code = (string) preg_replace('/^act_/', '', trim($data['code']));
        $key = trim($data['keys']['token'] ?? '');
        $rate = Money::read($data['rate']);
        if ($old !== null && $old->code !== $code && $key === '') {
            // The key that is kept belongs to the account it was typed for.
            throw ValidationException::withMessages(['keys.token' => __('ads.spend.key')]);
        }
        $wrong = array_filter([
            'code' => preg_match('/^\d{5,30}$/D', $code) === 1 ? '' : __('ads.spend.code'),
            'keys.token' => $key === '' || preg_match('/^[A-Za-z0-9_|-]{30,500}$/D', $key) === 1 ? '' : __('ads.wrong.key'),
            'rate' => $rate !== null && $rate >= 5000 && $rate <= 50000 ? '' : __('ads.spend.rate'),
        ]);
        if ($wrong !== []) {
            throw ValidationException::withMessages($wrong);
        }

        $new = ['code' => $code, 'rate' => bcdiv((string) $rate, '100', 2), 'state' => 'new', 'next_at' => now(), ...($key === '' ? [] : ['secret' => $key, 'key_end' => substr($key, -4)])];
        // Another account begins from the start.
        $old !== null && $old->code !== $code && $new['read_at'] = null;
        $old === null ? $old = SpendAccount::query()->create($new + ['place' => 'meta']) : $old->update($new);
        $audit->write('ads.spend_account', $old, [], ['code' => $code, 'rate' => $new['rate'], 'new_key' => $key !== '']);

        return back()->with('note', __('ads.spend.connected'));
    }

    public function disconnect(Shop $shop, AuditLog $audit): RedirectResponse
    {
        $found = SpendAccount::query()->where('place', 'meta')->firstOrFail();
        $audit->write('ads.spend_account_gone', $found, ['code' => $found->code], []);
        $found->delete();

        return back()->with('note', __('ads.spend.gone'));
    }

    public function names(): JsonResponse
    {
        return response()->json(Campaign::query()->orderByDesc('id')->limit(200)->get(['id', 'name']));
    }

    /** A person knows it better than the link: "I saw it on your page". */
    public function order(Request $request, Shop $shop, int $order): RedirectResponse
    {
        $data = $request->validate(['campaign' => ['nullable', 'integer']]);
        $campaign = isset($data['campaign']) ? Campaign::query()->findOrFail((int) $data['campaign']) : null;
        $found = DB::transaction(function () use ($order, $campaign): Order {
            $found = Order::query()->lockForUpdate()->findOrFail($order);
            if ($found->campaign_id !== $campaign?->id) {
                $found->update(['campaign_id' => $campaign?->id]);
                History::add($found, 'campaign', $campaign?->name);
            }

            return $found;
        });

        return OrderController::backTo($request, $shop, $found);
    }
}
