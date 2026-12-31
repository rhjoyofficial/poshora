<?php

namespace App\Modules\Ads\Http;

use App\Http\Controllers\Controller;
use App\Modules\Ads\Actions\KeepSpend;
use App\Modules\Ads\FromAd;
use App\Modules\Ads\Models\AdDay;
use App\Modules\Ads\Models\Campaign;
use App\Modules\Ads\Models\SpendAccount;
use App\Modules\Buying\Http\BuyingInput;
use App\Modules\Orders\Actions\History;
use App\Modules\Orders\Http\OrderController;
use App\Modules\Orders\Models\Order;
use App\Modules\Profit\ByCampaign;
use App\Modules\Profit\Http\AccountsController;
use App\Modules\Profit\Period;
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
            'told' => AdDay::query()->where('how', 'read')->distinct()->pluck('campaign_id'), 'twice' => $this->twice($account, $in),
            // The newest, and those that somebody was just told to choose from.
            'campaigns' => Campaign::query()->orderByDesc('id')->limit(200)->get(['id', 'name', 'place'])
                ->concat(Campaign::query()->whereKey((array) $request->session()->get('ads_choose', []))->get(['id', 'name', 'place']))->unique('id')->values(),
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
        $name = Campaign::named($data['name'] ?? null);
        if (! isset($data['campaign']) && $name === null) {
            throw ValidationException::withMessages(['name' => __('ads.spend.name')]);
        }

        $before = DB::transaction(function () use ($data, $name, $keep, $from, $to, $amount): int {
            $place = $data['place'] ?? 'other';
            $campaign = isset($data['campaign']) ? Campaign::query()->findOrFail((int) $data['campaign']) : $this->byName($place, (string) $name);

            return $keep->type($campaign, $from, $to, $amount) ?? throw ValidationException::withMessages(['amount' => __('ads.spend.read_already')]);
        });

        // Two boosts on one day are typed as one sum, so it is said when a number took the place of another.
        return back()->with('note', $before === 0 || $before === $amount ? __('ads.spend.saved') : __('ads.spend.replaced', ['amount' => Money::show($before)]));
    }

    /** One that a person made or the ad account told. Anybody can write a name into a link, so such a one has to be chosen by hand. */
    private function byName(string $place, string $name): Campaign
    {
        $same = Campaign::query()->where('place', $place)->whereRaw('lower(name) = lower(?)', [$name])->orderByRaw('outside_id is null, id desc')->get();
        $told = AdDay::query()->where('how', 'read')->whereIn('campaign_id', $same->modelKeys())->distinct()->pluck('campaign_id')->all();
        $sure = $same->first(fn (Campaign $one) => $one->outside_id === null || in_array($one->id, $told, true));
        if ($sure === null && $same->isNotEmpty()) {
            session()->flash('ads_choose', $same->modelKeys());
            throw ValidationException::withMessages(['name' => __('ads.spend.from_link')]);
        }

        return $sure ?? Campaign::query()->create(['place' => $place, 'name' => $name]);
    }

    /** Typed for a campaign without their number, on days for which the ad account tells the cost of all its campaigns. Only the month that was on the page, and only what stood there. */
    public function drop(Request $request, Shop $shop, int $campaign, AuditLog $audit): RedirectResponse
    {
        $found = Campaign::query()->whereNull('outside_id')->findOrFail($campaign);
        $told = SpendAccount::query()->where('place', $found->place)->first()?->tells() ?? abort(404);
        $in = Period::month((string) $request->validate(['month' => ['required', 'string', 'max:7'], 'amount' => ['required', 'integer']])['month']) ?? abort(404);
        $seen = $request->integer('amount');
        DB::transaction(function () use ($found, $told, $in, $seen, $audit): void {
            $days = AdDay::query()->where('campaign_id', $found->id)->where('how', 'typed')->whereBetween('day', [max($told[0], $in->first), min($told[1], $in->last)]);
            $amount = (int) $days->clone()->lockForUpdate()->get()->sum('amount');
            if ($amount !== $seen) {
                throw ValidationException::withMessages(['twice' => __('ads.spend.moved')]);
            }
            $audit->write('ads.typed_gone', $found, ['amount' => $amount, 'from' => $days->clone()->min('day'), 'to' => $days->clone()->max('day')], []);
            $days->delete();
        });

        return back()->with('note', __('ads.spend.dropped'));
    }

    public function rename(Request $request, Shop $shop, int $campaign): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $found = Campaign::query()->findOrFail($campaign);
        // The ad account would write its own name over it.
        abort_if(AdDay::query()->where('campaign_id', $found->id)->where('how', 'read')->exists(), 409);
        $found->update(['name' => Campaign::named($data['name']) ?? throw ValidationException::withMessages(['name' => __('ads.spend.name')])]);

        return back()->with('note', __('ads.spend.renamed'));
    }

    /** @return list<array{id: int, name: string, amount: int}> */
    private function twice(?SpendAccount $account, Period $in): array
    {
        $told = $account?->tells();
        if ($account === null || $told === null) {
            return [];
        }

        return array_values(Campaign::query()->toBase()->join('ad_days', fn ($join) => $join->on('ad_days.campaign_id', '=', 'campaigns.id')->on('ad_days.shop_id', '=', 'campaigns.shop_id'))
            ->where('place', $account->place)->whereNull('outside_id')->where('how', 'typed')->whereBetween('day', [max($told[0], $in->first), min($told[1], $in->last)])
            ->groupBy('campaigns.id', 'name')->orderBy('campaigns.id')->selectRaw('campaigns.id, name, sum(amount) as amount')->get()
            ->map(fn (object $row) => ['id' => (int) $row->id, 'name' => (string) $row->name, 'amount' => (int) $row->amount])->all());
    }

    /** The account that tells the cost by itself. The key is never shown again. */
    public function connect(Request $request, Shop $shop, AuditLog $audit, KeepSpend $keep): RedirectResponse
    {
        $old = SpendAccount::query()->where('place', 'meta')->first();
        $data = $request->validate(['code' => ['required', 'string', 'max:40'], 'keys' => ['nullable', 'array'], 'keys.token' => [$old === null ? 'required' : 'nullable', 'string', 'max:600'], 'rate' => ['required', 'string', 'max:12'], 'again' => ['nullable', 'boolean']], ['keys.token.required' => __('ads.spend.key')]);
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
        $old !== null && $old->code !== $code && $new += ['read_at' => null, 'told_from' => null];
        $old === null ? $old = SpendAccount::query()->create($new + ['place' => 'meta']) : $old->update($new);
        if ($data['again'] ?? false) {
            $keep->rate($old, $new['rate']);
        }
        $audit->write('ads.spend_account', $old, [], ['code' => $code, 'rate' => $new['rate'], 'new_key' => $key !== '', 'days_too' => $data['again'] ?? false]);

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
