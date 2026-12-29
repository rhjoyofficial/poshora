<?php

namespace App\Modules\Domains\Http;

use App\Http\Controllers\Controller;
use App\Modules\Domains\Actions\AddDomain;
use App\Modules\Domains\Actions\CheckDomain;
use App\Modules\Domains\Actions\RemoveDomain;
use App\Modules\Domains\Models\Domain;
use App\Modules\Domains\OwnDomain;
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
                'records' => $this->records($domain, $shop),
            ],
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
