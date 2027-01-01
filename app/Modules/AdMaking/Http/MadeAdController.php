<?php

namespace App\Modules\AdMaking\Http;

use App\Http\Controllers\Controller;
use App\Modules\AdMaking\Actions\JoinMaker;
use App\Modules\AdMaking\Actions\PressAd;
use App\Modules\AdMaking\Making;
use App\Modules\AdMaking\Models\MadeAd;
use App\Modules\AdMaking\Models\MakerAccount;
use App\Modules\AdMaking\Place;
use App\Modules\Ads\Models\SpendAccount;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\PhotoStore;
use App\Modules\Orders\Actions\History;
use App\Modules\Shopfront\Models\ShopPicture;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use App\Support\Money;
use App\Support\Words;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Ads in the seller's own ad account, always made switched off. The account is joined by the owner, because its key can spend money there. */
final class MadeAdController extends Controller
{
    private const A_PAGE = 20;

    public function index(Request $request): Response
    {
        $account = self::offered();
        $ads = MadeAd::query()->with(['product.photos', 'picture'])->orderByDesc('id')->simplePaginate(self::A_PAGE)->withQueryString();

        return Inertia::render('ads/index', [
            'account' => $account === null ? null : [
                'name' => $account->name, 'code' => $account->code, 'currency' => $account->currency, 'rate' => $account->rate === null ? null : Money::plain((int) bcmul($account->rate, '100', 0)),
                'key_end' => $account->key_end, 'pages' => $account->pages, 'page' => $account->page_id, 'state' => $account->state,
            ],
            'is_owner' => self::isOwner($request), 'practice' => config('poshora.ads.make') === 'practice',
            // What was typed for reading the cost, so that it is not asked twice.
            'known' => self::isOwner($request) && $account === null ? SpendAccount::query()->where('place', 'meta')->first(['code', 'rate'])?->only(['code', 'rate']) : null,
            'ads' => array_map(self::row(...), $ads->items()), 'before' => $ads->previousPageUrl(), 'after' => $ads->nextPageUrl(),
        ]);
    }

    public function start(Request $request, Shop $shop): RedirectResponse
    {
        self::offered();
        $typed = $request->validate(['product' => ['required', 'integer', 'min:1', 'max:999999999999999999'], 'picture' => ['nullable', 'integer', 'min:1', 'max:999999999999999999']]);
        [$product, $picture] = [(int) $typed['product'], isset($typed['picture']) ? (int) $typed['picture'] : null];
        $ad = DB::transaction(function () use ($product, $picture): MadeAd {
            Product::query()->where('status', 'live')->whereKey($product)->exists() || throw ValidationException::withMessages(['product' => __('ad_making.product_gone')]);
            $picture === null || ShopPicture::query()->whereKey($picture)->exists() || throw ValidationException::withMessages(['picture' => __('ad_making.no_picture')]);
            // Somebody went to make a picture for a draft that was begun.
            $begun = $picture === null ? null : MadeAd::query()->where('state', 'draft')->where('product_id', $product)->whereNull('picture_id')->orderByDesc('id')->lockForUpdate()->first();
            if ($begun !== null) {
                $begun->update(['picture_id' => $picture]);

                return $begun;
            }
            MadeAd::query()->where('state', 'draft')->count() < Making::DRAFTS || throw ValidationException::withMessages(['product' => __('ad_making.many', ['most' => Making::DRAFTS])]);

            return MadeAd::query()->create(['product_id' => $product, 'picture_id' => $picture, 'by_name' => History::person()]);
        });

        return to_route('made-ads.one', [$shop, $ad->id]);
    }

    public function show(Shop $shop, string $made): Response
    {
        $account = self::offered();
        $ad = MadeAd::query()->with(['product.photos', 'picture'])->findOrFail((int) $made);

        return Inertia::render('ads/one', [
            'ad' => [
                ...self::row($ad), 'product_id' => $ad->product_id, 'text' => $ad->text, 'place' => $ad->place, 'age_from' => $ad->age_from, 'age_to' => $ad->age_to, 'picture_id' => $ad->picture_id,
                'live' => $ad->product->status === 'live' && $ad->product->binned_at === null,
                'shown' => $ad->state !== 'draft' || Making::isShown($shop, $ad->product),
                'was_on' => $ad->was_on, 'seen_off' => $ad->seen_off, 'differs' => $ad->differs,
                // After the picture the campaign is asked for, and an answer that was lost can have made one.
                'begun' => $ad->campaign_no !== null || ($ad->picture_no !== null && $ad->why !== 'refused'),
                'there' => $ad->campaign_no === null || $ad->frozen === null ? null : 'https://www.facebook.com/adsmanager/manage/campaigns?act='.$ad->frozen['account'].'&selected_campaign_ids='.$ad->campaign_no,
                'ends' => $ad->frozen === null ? null : ($ad->frozen['set']['end_time'] ?? null),
            ],
            'account' => $account === null ? null : ['name' => $account->name, 'ready' => $account->isReady(), 'page' => array_find($account->pages, fn (array $one) => $one['id'] === $account->page_id)['name'] ?? null],
            'places' => array_column(Place::cases(), 'value'), 'around' => Place::AROUND,
            'bounds' => ['least' => Making::LEAST, 'most' => Making::MOST, 'days' => Making::DAYS, 'text' => Making::TEXT],
        ]);
    }

    /** Saves the draft, and with "press" sends exactly what was saved. */
    public function save(Request $request, Shop $shop, string $made, PressAd $press): RedirectResponse
    {
        self::offered();
        $typed = $request->validate([
            'picture' => ['nullable', 'integer', 'min:1', 'max:999999999999999999'], 'text' => ['nullable', 'string', 'max:2000'], 'day' => ['nullable', 'string', 'max:20'], 'days' => ['nullable', 'integer'],
            'place' => ['required', Rule::enum(Place::class)], 'age_from' => ['required', 'integer'], 'age_to' => ['required', 'integer'], 'press' => ['nullable', 'boolean'],
        ]);
        $text = trim(Words::clean((string) ($typed['text'] ?? ''), true));
        $day = trim((string) ($typed['day'] ?? '')) === '' ? null : (Money::read($typed['day']) ?? 0);
        $days = isset($typed['days']) ? (int) $typed['days'] : null;
        [$from, $to] = [(int) $typed['age_from'], (int) $typed['age_to']];
        $wrong = array_filter([
            'text' => mb_strlen($text) <= Making::TEXT ? '' : __('validation.max.string', ['attribute' => __('ui.made_ad.text'), 'max' => Making::TEXT]),
            'day_amount' => $day === null || ($day >= Making::LEAST && $day <= Making::MOST && $day % 100 === 0) ? '' : __('ad_making.day_amount', ['least' => Money::show(Making::LEAST), 'most' => Money::show(Making::MOST)]),
            'days' => $days === null || ($days >= 1 && $days <= Making::DAYS) ? '' : __('ad_making.days', ['most' => Making::DAYS]),
            'age' => $from >= 18 && $to <= 65 && $from <= $to ? '' : __('ad_making.age'),
        ]);
        $wrong === [] || throw ValidationException::withMessages($wrong);

        DB::transaction(function () use ($made, $typed, $text, $day, $days, $from, $to): void {
            $ad = MadeAd::query()->lockForUpdate()->findOrFail((int) $made);
            $ad->state === 'draft' || throw ValidationException::withMessages(['press' => __('ad_making.pressed')]);
            $picture = isset($typed['picture']) ? (int) $typed['picture'] : null;
            $picture === null || ShopPicture::query()->whereKey($picture)->exists() || throw ValidationException::withMessages(['picture' => __('ad_making.no_picture')]);
            $ad->update(['picture_id' => $picture, 'text' => $text === '' ? null : $text, 'day_amount' => $day, 'days' => $days, 'place' => $typed['place'], 'age_from' => $from, 'age_to' => $to]);
        });
        if (! ($typed['press'] ?? false)) {
            return back()->with('note', __('ad_making.saved'));
        }
        $press($shop, (int) $made);

        return back()->with('note', __('ad_making.asked'));
    }

    /** What is over stays as it is. Another try begins as a draft with the same words. */
    public function again(Shop $shop, string $made): RedirectResponse
    {
        self::offered();
        $ad = DB::transaction(function () use ($made): MadeAd {
            $old = MadeAd::query()->where('state', 'failed')->findOrFail((int) $made);
            MadeAd::query()->where('state', 'draft')->count() < Making::DRAFTS || throw ValidationException::withMessages(['press' => __('ad_making.many', ['most' => Making::DRAFTS])]);

            return MadeAd::query()->create([...$old->only(['product_id', 'picture_id', 'text', 'day_amount', 'days', 'place', 'age_from', 'age_to']), 'by_name' => History::person()]);
        });

        return to_route('made-ads.one', [$shop, $ad->id]);
    }

    public function drop(Shop $shop, string $made): RedirectResponse
    {
        MadeAd::query()->where('state', 'draft')->findOrFail((int) $made)->delete();

        return to_route('made-ads', $shop)->with('note', __('ad_making.dropped'));
    }

    public function join(Request $request, Shop $shop, JoinMaker $join): RedirectResponse
    {
        self::offered();
        self::ownerOnly($request);
        $typed = $request->validate(['code' => ['required', 'string', 'max:40'], 'keys' => ['required', 'array'], 'keys.token' => ['required', 'string', 'max:600'], 'rate' => ['nullable', 'string', 'max:12']], ['code.required' => __('ad_making.no_code'), 'keys.token.required' => __('ads.spend.key')]);
        $join($typed['code'], $typed['keys']['token'], $typed['rate'] ?? null);

        return back()->with('note', __('ad_making.joined'));
    }

    public function page(Request $request, Shop $shop): RedirectResponse
    {
        self::offered();
        self::ownerOnly($request);
        $page = $request->validate(['page' => ['required', 'string', 'max:30']])['page'];
        DB::transaction(function () use ($page): void {
            $account = MakerAccount::query()->lockForUpdate()->firstOrFail();
            in_array($page, array_column($account->pages, 'id'), true) || abort(404);
            $account->update(['page_id' => $page]);
        });

        return back()->with('note', __('ad_making.page_kept'));
    }

    public function leave(Request $request, Shop $shop, AuditLog $audit): RedirectResponse
    {
        self::ownerOnly($request);
        $account = MakerAccount::query()->firstOrFail();
        $audit->write('ad_making.left', $account, ['code' => $account->code], []);
        $account->delete();

        return back()->with('note', __('ad_making.left'));
    }

    /** @return array{id: int, name: string, photo: string|null, state: string, why: string|null, day: int|null, days: int|null, at: string, by: string} */
    private static function row(MadeAd $ad): array
    {
        return [
            'id' => $ad->id, 'name' => $ad->product->name, 'photo' => $ad->picture !== null ? PhotoStore::url($ad->picture->path, 320) : $ad->product->photos->first()?->url(320),
            'state' => $ad->state, 'why' => $ad->why, 'day' => $ad->day_amount, 'days' => $ad->days, 'at' => ($ad->asked_at ?? $ad->created_at)->toIso8601String(), 'by' => $ad->by_name,
        ];
    }

    private static function offered(): ?MakerAccount
    {
        abort_unless(Making::isOffered(), 404);

        return MakerAccount::mine();
    }

    private static function isOwner(Request $request): bool
    {
        $member = $request->attributes->get('member');

        return $member instanceof Member && $member->role === Role::Owner;
    }

    private static function ownerOnly(Request $request): void
    {
        abort_unless(self::isOwner($request), 403);
    }
}
