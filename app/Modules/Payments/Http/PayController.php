<?php

namespace App\Modules\Payments\Http;

use App\Http\Controllers\Controller;
use App\Modules\Orders\Models\Order;
use App\Modules\Payments\Actions\GiveBack;
use App\Modules\Payments\Actions\PhoneCode;
use App\Modules\Payments\Actions\SavePayAccount;
use App\Modules\Payments\Actions\SettleBack;
use App\Modules\Payments\Actions\SettleTry;
use App\Modules\Payments\Jobs\AskBack;
use App\Modules\Payments\Jobs\AskTry;
use App\Modules\Payments\Models\PayAccount;
use App\Modules\Payments\Models\PayClaim;
use App\Modules\Payments\Models\PayNumber;
use App\Modules\Payments\Models\PayPhone;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Payments\PayFailed;
use App\Modules\Payments\PayRefused;
use App\Modules\Shops\Models\Shop;
use App\Support\Money;
use App\Support\Typed;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** The shop's own bKash account, and the payments that need a person. */
final class PayController extends Controller
{
    private const ASKS = ['username', 'password', 'app_key', 'app_secret'];

    public function show(Shop $shop): Response
    {
        $now = PayAccount::current()->first();

        return Inertia::render('payments/account', [
            'account' => $now === null ? null : ['end' => $now->key_end, 'ready' => $now->state === 'ready'],
            'numbers' => PayNumber::query()->get()->mapWithKeys(fn (PayNumber $one) => [$one->how => ['number' => $one->number, 'is_on' => $one->is_on, 'charge' => $one->charge === 0 ? null : NumberController::percent($one->charge), 'bank' => $one->bank]])->all(), 'ways' => PayNumber::WAYS,
            'phones' => ! config('poshora.pay_phones.on') ? null : PayPhone::working()->orderBy('id')->get()->map(fn (PayPhone $one) => [
                'id' => $one->id, 'name' => $one->name, 'heard' => $one->heard_at?->toIso8601String(), 'silent' => ($one->heard_at ?? $one->created_at)->lessThan(now()->subDay()),
                'deaf' => $one->reads === false,
                'strange' => $one->strange_at !== null && $one->strange_at->greaterThan(now()->subDays(7)) ? $one->strange_how : null,
            ])->all(),
            'code' => session('phone_code'), 'app' => (string) config('poshora.pay_phones.app'), 'most' => (int) config('poshora.pay_phones.most'), 'mostADay' => (int) config('poshora.pay_phones.most_a_day'),
            'offered' => config('poshora.pay.driver') !== 'off', 'practice' => config('poshora.pay.driver') === 'practice' && ! app()->isProduction(),
        ]);
    }

    /** The code is shown once, on the page that comes next. */
    public function addPhone(Request $request, Shop $shop, PhoneCode $phones): RedirectResponse
    {
        abort_unless((bool) config('poshora.pay_phones.on'), 404);

        return to_route('pay', $shop)->with('phone_code', $phones->make($shop, (int) $request->user()?->getAuthIdentifier()));
    }

    public function dropPhone(Shop $shop, int $phone, PhoneCode $phones): RedirectResponse
    {
        $phones->off($phone);

        return to_route('pay', $shop)->with('note', __('payments.phone_off'));
    }

    /** A page of its own: the person proves who they are before anything secret is typed. */
    public function form(Shop $shop): Response
    {
        abort_if(config('poshora.pay.driver') === 'off', 404);

        return Inertia::render('payments/keys', ['asks' => self::ASKS]);
    }

    public function save(Request $request, Shop $shop, SavePayAccount $save): RedirectResponse
    {
        abort_if(config('poshora.pay.driver') === 'off', 404);
        // Everything secret is under "keys", which is never kept in a session or a log.
        $keys = $request->validate([
            'keys' => ['required', 'array:'.implode(',', self::ASKS)], ...array_fill_keys(array_map(fn (string $key) => "keys.$key", self::ASKS), ['required', 'string', 'max:500']),
        ])['keys'];
        try {
            $save->keys($keys);
        } catch (PayFailed $e) {
            throw ValidationException::withMessages(['keys.username' => __("payments.failed.$e->why")]);
        }

        return to_route('pay', $shop)->with('note', __('payments.connected'));
    }

    public function off(Shop $shop, SavePayAccount $save): RedirectResponse
    {
        $save->off();

        return to_route('pay', $shop)->with('note', __('payments.off'));
    }

    /** Payments that no machine can finish, and what buyers say they have sent. */
    public function look(Shop $shop): Response
    {
        // The oldest first: that buyer has waited longest.
        $claims = PayClaim::waiting()->with(['order' => fn ($order) => $order->withoutGlobalScope('bin')])->orderBy('id')->limit(100)->get();
        $orders = $claims->mapWithKeys(fn (PayClaim $claim) => [$claim->id => ['number' => $claim->order?->number, 'name' => $claim->order?->name]]);

        return Inertia::render('payments/look', ['claims' => array_map(fn (array $row) => $row + $orders[$row['id']], ClaimBox::rows($claims)), 'rows' => PayTry::forAPerson()->with(['order' => fn ($order) => $order->withoutGlobalScope('bin')])->orderBy('id')->limit(100)->get()->map(fn (PayTry $try) => [
            'id' => $try->id, 'order' => $try->order_id, 'number' => $try->order?->number, 'name' => $try->order?->name, 'amount' => $try->amount,
            'why' => match (true) {
                $try->state === 'unsure' => $try->reason ?? 'silent',
                $try->placed_at === null => 'no_place',
                default => 'back',
            }, 'at' => $try->created_at->toIso8601String(),
        ])->all()]);
    }

    public function place(Shop $shop, int $order, int $payment, SettleTry $settle): RedirectResponse
    {
        $try = $this->find($order, $payment);
        $settle->place($try->id);
        if ($try->refresh()->placed_at === null) {
            throw ValidationException::withMessages(['payment' => __($try->backs()->where('state', '<>', 'failed')->exists() ? 'payments.part_went_back' : ($try->reason === 'counted' ? 'payments.counted' : 'payments.still_no_place'))]);
        }

        return back()->with('note', __('payments.placed'));
    }

    /** Asked right now, while the person waits. Not through the queue: it forgets the shop of this page before it begins. */
    public function again(Shop $shop, int $order, int $payment, SettleTry $settle): RedirectResponse
    {
        $try = $this->find($order, $payment);
        if (! $settle->again($try->id)) {
            throw ValidationException::withMessages(['payment' => __('payments.moved_on')]);
        }
        app()->call([new AskTry($shop->id, $try->id), 'handle']);

        return back()->with('note', __($try->refresh()->state === 'unsure' ? 'payments.no_answer' : 'payments.answered'));
    }

    public function againBack(Shop $shop, int $order, int $payment, int $back, SettleBack $settle): RedirectResponse
    {
        $found = $this->find($order, $payment)->backs()->findOrFail($back);
        if (! $settle->again($found->id)) {
            throw ValidationException::withMessages(['payment' => __('payments.moved_on')]);
        }
        app()->call([new AskBack($shop->id, $found->id), 'handle']);

        return back()->with('note', __($found->refresh()->state === 'unsure' ? 'payments.no_answer' : 'payments.answered'));
    }

    public function settled(Shop $shop, int $order, int $payment, SettleTry $settle): RedirectResponse
    {
        if (! $settle->settled($this->find($order, $payment)->id)) {
            throw ValidationException::withMessages(['payment' => __('payments.moved_on')]);
        }

        return back()->with('note', __('payments.settled'));
    }

    public function never(Shop $shop, int $order, int $payment, SettleTry $settle): RedirectResponse
    {
        if (! $settle->never($this->find($order, $payment)->id)) {
            throw ValidationException::withMessages(['payment' => __('payments.moved_on')]);
        }

        return back()->with('note', __('payments.never'));
    }

    public function neverBack(Shop $shop, int $order, int $payment, int $back, SettleBack $settle): RedirectResponse
    {
        if (! $settle->never($this->find($order, $payment)->backs()->findOrFail($back)->id)) {
            throw ValidationException::withMessages(['payment' => __('payments.moved_on')]);
        }

        return back()->with('note', __('payments.never_back'));
    }

    public function giveBack(Request $request, Shop $shop, int $order, int $payment, GiveBack $give): RedirectResponse
    {
        $request->validate(['amount' => ['required', 'string', 'max:20'], 'key' => ['required', 'uuid']]);
        $amount = Money::read(Typed::text($request, 'amount'));
        if ($amount === null || $amount < 100) {
            throw ValidationException::withMessages(['amount' => __('payments.amount')]);
        }
        try {
            $back = $give($this->find($order, $payment)->id, $amount, strtolower(Typed::text($request, 'key')));
        } catch (PayRefused $e) {
            throw ValidationException::withMessages(['amount' => __("payments.refused.$e->why")]);
        }
        if ($back->state === 'failed') {
            throw ValidationException::withMessages(['amount' => __('payments.not_given')]);
        }

        return back()->with('note', __($back->state === 'done' ? 'payments.given' : 'payments.asking', ['amount' => Money::show($amount)]));
    }

    private function find(int $order, int $payment): PayTry
    {
        return PayTry::query()->where('order_id', Order::withBinned()->whereKey($order)->valueOrFail('id'))->findOrFail($payment);
    }
}
