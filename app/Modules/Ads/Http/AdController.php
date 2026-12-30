<?php

namespace App\Modules\Ads\Http;

use App\Http\Controllers\Controller;
use App\Modules\Ads\Actions\SaveAds;
use App\Modules\Ads\Enums\AdPlace;
use App\Modules\Ads\Models\AdAccount;
use App\Modules\Domains\Models\Domain;
use App\Modules\Shopfront\Models\ShopFront;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class AdController extends Controller
{
    public function show(): Response
    {
        $front = ShopFront::mine();
        $accounts = AdAccount::query()->get();
        $places = [];
        foreach (AdPlace::cases() as $place) {
            $one = $accounts->firstWhere('place', $place);
            $places[] = [
                'name' => $place->value, 'label' => $place->label(), 'code' => $one->code ?? '', 'takes_key' => $place->takesKey(),
                'key_end' => $one?->key_end, 'state' => $one?->state, 'heard_at' => $one?->heard_at?->toIso8601String(),
            ];
        }

        return Inertia::render('shopfront/ads', [
            'places' => $places, 'count_on' => $front->ads_count_on, 'match' => $front->ads_match, 'seen' => SaveAds::sign($front, $accounts),
            'own_domain' => Domain::query()->where('state', 'live')->value('host'),
        ]);
    }

    public function save(Request $request, SaveAds $save): RedirectResponse
    {
        $typed = $request->validate([
            'codes' => ['required', 'array'], 'codes.*' => ['nullable', 'string', 'max:5000'],
            'keys' => ['nullable', 'array'], 'keys.*' => ['nullable', 'string', 'max:600'],
            'count_on' => ['required', Rule::in(['placed', 'confirmed'])], 'match' => ['required', 'boolean'],
        ]);

        $codes = $keys = $wrong = [];
        foreach (AdPlace::cases() as $place) {
            $code = trim((string) ($typed['codes'][$place->value] ?? ''));
            $codes[$place->value] = $code === '' ? null : $place->find($code);
            if ($code !== '' && $codes[$place->value] === null) {
                $wrong["codes.$place->value"] = __("ads.wrong.$place->value");
            }

            $key = $place->takesKey() ? trim((string) ($typed['keys'][$place->value] ?? '')) : '';
            $keys[$place->value] = $key === '' ? null : $key;
            if ($key !== '' && preg_match('/^[A-Za-z0-9_-]{30,500}$/D', $key) !== 1) {
                $wrong["keys.$place->value"] = __('ads.wrong.key');
            }
        }
        if ($wrong !== []) {
            throw ValidationException::withMessages($wrong);
        }

        $save($codes, $keys, $typed['count_on'], (bool) $typed['match'], $request->input('seen'));

        return back()->with('note', __('seller.saved'));
    }
}
