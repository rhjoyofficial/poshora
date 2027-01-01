<?php

namespace App\Modules\Shopfront\Http;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\PhotoStore;
use App\Modules\Design\Colour;
use App\Modules\Design\DesignRefused;
use App\Modules\Shopfront\Actions\SetSite;
use App\Modules\Shopfront\Library;
use App\Modules\Shopfront\Links;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shopfront\Site;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Modules\Signs\Sketches;
use App\Support\Audit\AuditLog;
use App\Support\Stamp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Name, logo and where else the shop can be found. It is live as soon as it is saved. */
final class DetailsController extends Controller
{
    private const FIELDS = ['motto', 'links', 'map'];

    public function show(Request $request, Shop $shop, Sketches $sketches): Response
    {
        $front = ShopFront::mine();

        return Inertia::render('shopfront/details', [
            'values' => [
                'seen' => Stamp::of($front, self::FIELDS).Stamp::of($shop, ['name']), 'name' => $shop->name, 'motto' => (string) $front->motto,
                'map' => (string) $front->map, 'links' => array_map(fn (string $place) => (string) ($front->links[$place] ?? ''), array_combine(array_keys(Links::PLACES), array_keys(Links::PLACES))),
            ],
            // Whoever may not spend credits in the chat does not spend them here.
            'drawn' => $this->member($request)->may(Permission::Design) ? $sketches->view() : null,
            'logo' => $front->logo === null ? null : ['url' => PhotoStore::url($front->logo, 480), 'alone' => $front->logo_alone],
            // For a first logo out of the name.
            'colour' => $front->colour === null || ! in_array($front->look, ShopFront::LOOKS, true) ? null : Colour::on($front->look, $front->colour)->hex,
            'look' => $front->look,
            'site' => ['seen' => Stamp::of($front, SetSite::FIELDS), 'site' => $front->site->value, 'sells' => $front->sells],
            'sites' => array_map(fn (Site $one) => ['name' => $one->value, 'sells' => $one->sells()], Site::cases()),
        ]);
    }

    public function save(Request $request, Shop $shop, AuditLog $audit): RedirectResponse
    {
        $typed = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:80'], 'motto' => ['nullable', 'string', 'max:80'],
            'map' => ['nullable', 'string', 'max:'.Links::TYPED], 'links' => ['present', 'array'], 'links.*' => ['nullable', 'string', 'max:'.Links::TYPED],
            'seen' => ['required', 'string'],
        ], attributes: ['name' => __('ui.details.name'), 'motto' => __('ui.details.motto'), 'map' => __('ui.details.map')]);

        $links = $wrong = [];
        foreach (array_keys(Links::PLACES) as $place) {
            $one = trim((string) ($typed['links'][$place] ?? ''));
            if ($one === '') {
                continue;
            }
            $links[$place] = Links::read($place, $one);
            $links[$place] ?? $wrong["links.$place"] = __('seller.link_wrong', ['place' => __("ui.details.place.$place")]);
        }
        $map = trim((string) ($typed['map'] ?? ''));
        $at = $map === '' ? null : Links::map($map);
        $map !== '' && $at === null && $wrong['map'] = __('seller.map_wrong');
        $wrong === [] || throw ValidationException::withMessages($wrong);

        DB::transaction(function () use ($shop, $typed, $links, $at, $audit): void {
            $front = ShopFront::query()->lockForUpdate()->firstOrFail();
            $held = Shop::query()->lockForUpdate()->findOrFail($shop->id);
            Stamp::of($front, self::FIELDS).Stamp::of($held, ['name']) === $typed['seen'] || throw ValidationException::withMessages(['seen' => __('seller.changed_by_other')]);

            $before = ['name' => $held->name, ...$front->only('motto', 'links', 'map')];
            $held->update(['name' => trim($typed['name'])]);
            $front->update(['motto' => $typed['motto'] ?? null, 'links' => $links, 'map' => $at]);
            $after = ['name' => $held->name, ...$front->only('motto', 'links', 'map')];
            $before === $after || $audit->write('details.changed', $front, $before, $after);
        });

        return back()->with('note', __('seller.saved'));
    }

    public function site(Request $request, Shop $shop, SetSite $set): RedirectResponse
    {
        $typed = $request->validate(['site' => ['required', Rule::enum(Site::class)], 'sells' => ['required', 'boolean'], 'seen' => ['required', 'string']]);
        $set($shop, Site::from($typed['site']), (bool) $typed['sells'], $typed['seen'], $this->member($request)->may(Permission::CloseShop));

        return back()->with('note', __('seller.saved'));
    }

    public function logo(Request $request, Shop $shop, Library $library, AuditLog $audit): RedirectResponse
    {
        $typed = $request->validate(['file' => ['required_without:picture', 'file', 'max:8192'], 'picture' => ['integer'], 'alone' => ['required', 'boolean']], attributes: ['file' => __('ui.details.logo')]);
        if (isset($typed['picture'])) {
            return $this->drawn((int) $typed['picture'], $library, $audit);
        }
        $file = $typed['file'];
        $logo = $file instanceof UploadedFile ? $library->add($file, sign: true) : null;
        $logo ?? throw ValidationException::withMessages(['file' => __('products.photo_wrong')]);

        $this->keep($audit, ['logo' => $logo['path'], 'logo_width' => $logo['width'], 'logo_height' => $logo['height'], 'logo_alone' => (bool) $typed['alone']]);

        return back()->with('note', __('seller.saved'));
    }

    /** One that was drawn for this shop. We put the name beside it ourselves. */
    private function drawn(int $id, Library $library, AuditLog $audit): RedirectResponse
    {
        abort_unless(in_array($id, Sketches::offered(), true), 404);
        DB::transaction(function () use ($id, $library, $audit): void {
            $one = $library->choose($id) ?? throw ValidationException::withMessages(['file' => __('seller.picture_missing')]);
            $this->keep($audit, ['logo' => $one['path'], 'logo_width' => $one['width'], 'logo_height' => $one['height'], 'logo_alone' => false]);
        });

        return back()->with('note', __('seller.saved'));
    }

    /** Asks for four signs. It takes credits, and the page waits for them. */
    public function draw(Request $request, Shop $shop, Sketches $sketches): RedirectResponse
    {
        $typed = $request->validate(['about' => ['required', 'string', 'min:2', 'max:'.Sketches::LONG], 'colour' => ['required', 'string', 'regex:/^#[0-9a-f]{6}$/D']], attributes: ['about' => __('ui.details.draw_about')]);
        try {
            $sketches->ask($this->member($request), $typed['about'], $typed['colour']);
        } catch (DesignRefused $e) {
            throw ValidationException::withMessages(['about' => __('seller.sign_'.$e->reason, ['count' => Sketches::price()])]);
        }

        return back();
    }

    private function member(Request $request): Member
    {
        $member = $request->attributes->get('member');

        return $member instanceof Member ? $member : abort(403);
    }

    /** Whether the name stands beside it. */
    public function alone(Request $request, Shop $shop, AuditLog $audit): RedirectResponse
    {
        $this->keep($audit, ['logo_alone' => (bool) $request->validate(['alone' => ['required', 'boolean']])['alone']]);

        return back();
    }

    /** The picture stays in the library. */
    public function drop(Shop $shop, AuditLog $audit): RedirectResponse
    {
        $this->keep($audit, ['logo' => null, 'logo_width' => null, 'logo_height' => null, 'logo_alone' => false]);

        return back()->with('note', __('seller.saved'));
    }

    /** @param array<string, mixed> $new */
    private function keep(AuditLog $audit, array $new): void
    {
        DB::transaction(function () use ($audit, $new): void {
            $front = ShopFront::query()->lockForUpdate()->firstOrFail();
            $before = $front->only('logo', 'logo_alone');
            $front->update($new);
            $audit->write('logo.changed', $front, $before, $front->only('logo', 'logo_alone'));
        });
    }
}
