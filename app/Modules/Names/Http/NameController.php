<?php

namespace App\Modules\Names\Http;

use App\Http\Controllers\Controller;
use App\Modules\Domains\Models\Domain;
use App\Modules\Messages\OwnerSms;
use App\Modules\Names\Contracts\NameSeller;
use App\Modules\Names\Holder;
use App\Modules\Names\Models\BoughtName;
use App\Modules\Names\NameFailed;
use App\Modules\Names\Names;
use App\Modules\Payments\PayRefused;
use App\Modules\Plans\Actions\OpenBill;
use App\Modules\Plans\Models\Bill;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use App\Support\Phone;
use App\Support\Typed;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response as Page;
use Symfony\Component\HttpFoundation\Response;

/** Buying a name of its own for the shop. For the owner alone, and the name is the owner's. */
final class NameController extends Controller
{
    public function show(Request $request, Shop $shop, Names $names): Page|RedirectResponse
    {
        abort_unless(Names::on(), 404);
        if (BoughtName::mine()->exists() || Domain::query()->exists()) {
            return to_route('domain', $shop);
        }
        $typed = mb_substr(Typed::text($request, 'name'), 0, 100);
        $read = $typed === '' ? null : Names::read($typed);
        $away = false;
        try {
            $found = $read === null ? [] : $names->look($read[0], $read[1]);
        } catch (NameFailed $e) {
            report($e);
            [$found, $away] = [[], true];
        }

        return Inertia::render('shops/buy-name', [
            'typed' => $typed === '' ? $shop->slug : $typed, 'asked' => $typed !== '', 'wrong' => $typed !== '' && $read === null, 'away' => $away, 'found' => $found,
            'me' => ['name' => preg_match('/^[\x20-\x7E]+$/D', (string) $request->user()?->name) === 1 ? $request->user()?->name : '', 'phone' => Phone::local($request->user()?->phone)],
        ]);
    }

    public function buy(Request $request, Shop $shop, NameSeller $seller, OpenBill $open): Response
    {
        abort_unless(Names::on(), 404);
        $request->merge(['postcode' => Phone::latinDigits(Typed::text($request, 'postcode'))]);
        $data = $request->validate(['key' => ['required', 'uuid'], 'wanted' => ['required', 'string', 'max:64'], 'seen' => ['required', 'integer'], ...Holder::rules()], ['name.regex' => __('domains.holder_name'), 'postcode.regex' => __('domains.postcode'), 'regex' => __('domains.latin')]);
        $data['phone'] = Phone::normalise($data['phone']) ?? throw ValidationException::withMessages(['phone' => __('domains.holder_phone')]);
        [$label, $ending] = Names::read($data['wanted']) ?? [null, null];
        $price = $ending === null ? null : Names::endings()[$ending];
        if ($label === null || $price === null || $price->first !== (int) $data['seen']) {
            throw ValidationException::withMessages(['wanted' => __('plans.changed')]);
        }
        $name = "$label.$ending";

        try {
            // Looked at once more: between the list and this press it may have gone.
            $offer = $seller->look([$name])[$name] ?? null;
        } catch (NameFailed) {
            throw ValidationException::withMessages(['wanted' => __('domains.seller_away')]);
        }
        if ($offer === null || $offer->first > $price->most_first || $offer->later > $price->most_later) {
            throw ValidationException::withMessages(['wanted' => __('domains.name_taken', ['name' => $name])]);
        }

        return $this->pay($open, $shop, ['what' => 'name', 'name' => $name], $price->first, $data['key'], function (Bill $bill) use ($data): void {
            $holder = Holder::from($data)->words();
            // The same form once more, but for somebody else: the old bill must not take the name for the first one.
            if (BoughtName::query()->firstOrCreate(['bill_id' => $bill->id], ['holder' => $holder])->holder != $holder) {
                throw new PayRefused('changed');
            }
        });
    }

    public function renew(Request $request, Shop $shop, OpenBill $open, NameSeller $seller, AuditLog $audit): Response
    {
        $data = $request->validate(['key' => ['required', 'uuid'], 'seen' => ['required', 'integer']]);
        $name = BoughtName::mine()->firstOrFail();
        $price = Names::endings()[explode('.', $name->name)[1]]->later ?? 0;
        if (! Names::on() || ! $name->canRenew() || $price !== (int) $data['seen']) {
            throw ValidationException::withMessages(['wanted' => __('plans.changed')]);
        }

        // Asked before any money is taken.
        return $this->left($name, $seller, $audit) ?? $this->pay($open, $shop, ['what' => 'renew', 'name' => $name->name], $price, $data['key']);
    }

    /** Sends the name to this shop once more, after it was taken off or another domain stood there. */
    public function connect(Shop $shop, NameSeller $seller, AuditLog $audit): RedirectResponse
    {
        $name = BoughtName::mine()->where('state', 'ours')->firstOrFail();
        if (Domain::query()->exists()) {
            throw ValidationException::withMessages(['wanted' => __('domains.one_only')]);
        }
        $left = $this->left($name, $seller, $audit);
        $left !== null || $name->update(['pointed_at' => null, 'tries' => 0, 'next_try_at' => now()]);

        return $left ?? back();
    }

    /** Who has this code can take the name away. So it is never kept, and the owner hears of it. */
    public function code(Shop $shop, NameSeller $seller, AuditLog $audit, OwnerSms $owner): RedirectResponse
    {
        $name = BoughtName::mine()->where('state', 'ours')->firstOrFail();
        abort_unless($name->movesFrom()?->isPast() === true, 404);
        if (($left = $this->left($name, $seller, $audit)) !== null) {
            return $left;
        }
        try {
            $code = $seller->code($name->name);
        } catch (NameFailed $e) {
            report($e);
            throw ValidationException::withMessages(['wanted' => __('domains.seller_away')]);
        }
        $name->update(['code_at' => now()]);
        $audit->write('name.code_shown', $name, after: ['name' => $name->name]);
        $owner->send($shop, 'name_code', ['name' => $name->name], warning: true);

        // Not a part of the page, because the browser keeps pages and shows them again when somebody goes back.
        Inertia::flash('name_code', $code);

        return back();
    }

    /** The owner may have taken the name to another company. Then it is an ordinary domain here from now on. */
    private function left(BoughtName $name, NameSeller $seller, AuditLog $audit): ?RedirectResponse
    {
        // A new name cannot move yet, and may be missing in their list for a while.
        if ($name->movesFrom()?->isPast() !== true) {
            return null;
        }
        try {
            if ($seller->held($name->name) !== null) {
                return null;
            }
        } catch (NameFailed $e) {
            report($e);
            throw ValidationException::withMessages(['wanted' => __('domains.seller_away')]);
        }
        DB::transaction(function () use ($name, $audit): void {
            DB::select('select name_gone(?)', [$name->id]);
            $audit->write('name.left', $name, after: ['name' => $name->name]);
        });

        return $name->refresh()->state === 'gone' ? back()->with('note', __('domains.left', ['name' => $name->name])) : null;
    }

    /**
     * @param  array<string, string|int>  $what
     * @param  (\Closure(Bill): mixed)|null  $with
     */
    private function pay(OpenBill $open, Shop $shop, array $what, int $seen, string $key, ?\Closure $with = null): Response
    {
        try {
            return Inertia::location($open($shop, $what, $seen, strtolower($key), $with));
        } catch (PayRefused $e) {
            throw ValidationException::withMessages(['wanted' => $e->why === 'off' ? __('domains.off') : OpenBill::why($e)]);
        }
    }
}
