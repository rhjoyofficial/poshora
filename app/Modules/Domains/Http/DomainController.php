<?php

namespace App\Modules\Domains\Http;

use App\Http\Controllers\Controller;
use App\Modules\Domains\Actions\AddDomain;
use App\Modules\Domains\Actions\CheckDomain;
use App\Modules\Domains\Actions\RemoveDomain;
use App\Modules\Domains\Models\Domain;
use App\Modules\Domains\OwnDomain;
use App\Modules\Names\Models\BoughtName;
use App\Modules\Names\Names;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Plans\Models\Bill;
use App\Modules\Shops\Models\Shop;
use App\Support\Hosts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class DomainController extends Controller
{
    public function show(Shop $shop): Response
    {
        $domain = Domain::query()->first();
        $bought = BoughtName::mine()->first();
        $ours = $bought !== null && $domain?->bare === $bought->name;
        $open = PayTry::query()->whereIn('state', ['paying', 'unsure'])->whereIn('bill_id', Bill::query()->whereIn('what', ['name', 'renew'])->select('id'))->first();

        return Inertia::render('shops/domain', [
            'free' => ['host' => $shop->address(), 'url' => Hosts::url($shop->address())],
            'domain' => $domain === null ? null : [
                'host' => $domain->host,
                'url' => Hosts::url($domain->host),
                'state' => $domain->state,
                'reason' => $domain->reason,
                'checked' => $domain->checked_at?->toIso8601String(),
                'trouble' => $domain->found['trouble'] ?? false,
                'certificate' => $domain->found['certificate'] ?? false,
                // We set a name that was bought here ourselves, so there is nothing to type anywhere.
                'records' => $ours ? [] : $this->records($domain, $shop),
            ],
            'sells' => Names::on(),
            'bought' => $bought === null ? null : $this->bought($bought),
            'not' => $bought !== null ? null : BoughtName::query()->where('state', 'no')->where('paid_at', '>', now()->subDays(14))->orderByDesc('id')->value('name'),
            // After a day no machine asks any more, and a person has to look.
            'open' => $open === null ? null : ['amount' => $open->amount, 'asks' => $open->next_ask_at !== null],
            'bills' => Bill::query()->where('state', 'paid')->whereIn('what', ['name', 'renew'])->orderByDesc('id')->limit(20)->get()->map(fn (Bill $bill) => ['id' => $bill->id, 'number' => $bill->number, 'name' => $bill->name, 'amount' => $bill->amount + $bill->vat]),
        ]);
    }

    public function add(Request $request, Shop $shop, AddDomain $add, CheckDomain $check): RedirectResponse
    {
        $typed = $request->validate(['domain' => ['required', 'string', 'max:300']], attributes: ['domain' => __('domains.field')])['domain'];
        $check($add($typed), $shop);

        return back();
    }

    /** Looks now. A name that was given up starts again from the beginning. */
    public function check(Shop $shop, CheckDomain $check): RedirectResponse
    {
        $domain = Domain::query()->firstOrFail();

        if ($domain->state === 'failed') {
            $domain->update(['state' => 'waiting', 'reason' => null, 'misses' => 0, 'started_at' => now()]);
            $domain->refresh();
            // One that we sold is set by us, so we set it once more.
            BoughtName::mine()->where('state', 'ours')->where('name', $domain->bare)->update(['pointed_at' => null, 'tries' => 0, 'next_try_at' => now()]);
        }

        $check($domain, $shop);

        return back();
    }

    public function remove(Shop $shop, RemoveDomain $remove): RedirectResponse
    {
        $domain = Domain::query()->firstOrFail();
        $remove($domain);

        return back()->with('note', __('domains.removed', ['host' => $domain->host]));
    }

    /** @return array<string, mixed> */
    private function bought(BoughtName $name): array
    {
        return [
            'name' => $name->name, 'state' => $name->state, 'why' => $name->why, 'renewing' => $name->renew_bill_id !== null, 'pointed' => $name->pointed_at !== null, 'late' => $name->isLate(),
            'until' => $name->until_day?->toDateString(), 'holder' => $name->holder['company'] ?? $name->holder['name'] ?? '', 'mail' => $name->holder['mail'] ?? '',
            // The world's rule: who does not press the link in that mail within 15 days finds the name switched off.
            'confirm' => $name->bought_at?->gt(now()->subDays(15)) ?? false,
            'renew' => Names::on() && $name->canRenew() ? Names::endings()[explode('.', $name->name)[1]]->later ?? null : null,
            'moves_from' => $name->movesFrom()?->setTimezone('Asia/Dhaka')->toDateString(), 'moves' => $name->movesFrom()?->isPast() ?? false,
        ];
    }

    /** @return list<array{type: string, name: string, value: string, ok: bool, seen: string|null, hidden: bool}> */
    private function records(Domain $domain, Shop $shop): array
    {
        $cname = $domain->found['cname'] ?? null;
        $rows = [[
            'type' => 'CNAME', 'name' => OwnDomain::label($domain->host), 'value' => $shop->domainTarget(),
            'ok' => $cname === $shop->domainTarget(), 'seen' => $cname, 'hidden' => $domain->found['hidden'] ?? false,
        ]];

        $ip = config('poshora.domains.bare_ip');

        if ($domain->bare !== null && is_string($ip) && $ip !== '') {
            $seen = $domain->found['bare'] ?? [];
            // A second address would send some buyers to the wrong place.
            $rows[] = [
                'type' => 'A', 'name' => '@', 'value' => $ip,
                'ok' => $seen === [$ip], 'seen' => $seen === [] ? null : implode(', ', $seen), 'hidden' => false,
            ];
        }

        return $rows;
    }
}
