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
        if ($offer === null || $offer->first > $price->most_first) {
            throw ValidationException::withMessages(['wanted' => __('domains.name_taken', ['name' => $name])]);
        }

        return $this->pay($open, $shop, ['what' => 'name', 'name' => $name], $price->first, $data['key'], fn (Bill $bill) => BoughtName::query()->create(['bill_id' => $bill->id, 'holder' => Holder::from($data)->words()]));
    }

    public function renew(Request $request, Shop $shop, OpenBill $open): Response
    {
        $data = $request->validate(['key' => ['required', 'uuid'], 'seen' => ['required', 'integer']]);
        $name = BoughtName::mine()->firstOrFail();
        $price = Names::endings()[explode('.', $name->name)[1]]->later ?? 0;
        if (! Names::on() || ! $name->canRenew() || $price !== (int) $data['seen']) {
            throw ValidationException::withMessages(['wanted' => __('plans.changed')]);
        }

        return $this->pay($open, $shop, ['what' => 'renew', 'name' => $name->name], $price, $data['key']);
    }

    /** Sends the name to this shop once more, after it was taken off or another domain stood there. */
    public function connect(Shop $shop): RedirectResponse
    {
        $name = BoughtName::mine()->where('state', 'ours')->firstOrFail();
        if (Domain::query()->exists()) {
            throw ValidationException::withMessages(['wanted' => __('domains.one_only')]);
        }
        $name->update(['pointed_at' => null, 'tries' => 0, 'next_try_at' => now()]);

        return back();
    }

    /** Who has this code can take the name away. So it is never kept, and the owner hears of it. */
    public function code(Shop $shop, NameSeller $seller, AuditLog $audit, OwnerSms $owner): RedirectResponse
    {
        $name = BoughtName::mine()->where('state', 'ours')->firstOrFail();
        abort_if($name->bought_at === null || $name->bought_at->copy()->addDays(BoughtName::STAYS)->isFuture(), 404);
        try {
            $code = $seller->code($name->name);
        } catch (NameFailed $e) {
            report($e);
            throw ValidationException::withMessages(['wanted' => __('domains.seller_away')]);
        }
        $audit->write('name.code_shown', $name, after: ['name' => $name->name]);
        $owner->send($shop, 'name_code', ['name' => $name->name]);

        return back()->with('name_code', $code);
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
