<?php

namespace App\Modules\Shopfront\Http;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\PhotoStore;
use App\Modules\Domains\Models\Domain;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shopfront\Preview;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use App\Support\Hosts;
use App\Support\Stamp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

final class LookController extends Controller
{
    private const TEXTS = ['headline', 'intro', 'picture'];

    public function show(Shop $shop): Response
    {
        $front = ShopFront::mine();
        $domain = Domain::query()->first();

        return Inertia::render('shopfront/look', [
            'looks' => ShopFront::LOOKS,
            'look' => $front->look,
            'first_page' => [
                'headline' => $front->headline ?? '', 'intro' => $front->intro ?? '',
                'picture' => $front->picture === null ? null : PhotoStore::url($front->picture, 480),
                'seen' => Stamp::of($front, self::TEXTS),
            ],
            'addresses' => [
                ['host' => $shop->address(), 'url' => Hosts::url($shop->address()), 'state' => 'live', 'own' => false],
                ...($domain === null ? [] : [['host' => $domain->host, 'url' => Hosts::url($domain->host), 'state' => $domain->state, 'own' => true]]),
            ],
        ]);
    }

    public function choose(Request $request, Shop $shop, AuditLog $audit): RedirectResponse
    {
        $look = $request->validate(['look' => ['required', 'string', 'in:'.implode(',', ShopFront::LOOKS)]])['look'];

        DB::transaction(function () use ($look, $audit): void {
            $front = ShopFront::query()->lockForUpdate()->firstOrFail();
            $before = $front->look;
            $front->update(['look' => $look]);
            $before !== $look && $audit->write('look.changed', $front, ['look' => $before], ['look' => $look]);
        });

        return back()->with('note', __('seller.look_taken'));
    }

    public function texts(Request $request, Shop $shop, PhotoStore $store, AuditLog $audit): RedirectResponse
    {
        $typed = $request->validate([
            'headline' => ['nullable', 'string', 'max:80'],
            'intro' => ['nullable', 'string', 'max:200'],
            'file' => ['nullable', 'file', 'max:8192'],
            'drop' => ['boolean'],
        ], attributes: ['headline' => __('ui.look_headline'), 'intro' => __('ui.look_intro'), 'file' => __('ui.photo')]);

        $file = $typed['file'] ?? null;
        $new = null;

        if ($file instanceof UploadedFile) {
            $new = $store->put($file) ?? throw ValidationException::withMessages(['file' => __('products.photo_wrong')]);
        }

        try {
            $gone = DB::transaction(function () use ($request, $typed, $new, $audit): ?string {
                $front = ShopFront::query()->lockForUpdate()->firstOrFail();
                Stamp::check($front, self::TEXTS, $request->input('seen'));
                $old = $front->picture;
                $front->fill(['headline' => $typed['headline'] ?? null, 'intro' => $typed['intro'] ?? null]);

                if ($new !== null || $request->boolean('drop')) {
                    $front->fill(['picture' => $new['path'] ?? null, 'picture_width' => $new['width'] ?? null, 'picture_height' => $new['height'] ?? null]);
                }

                $changed = array_keys($front->getDirty());
                $front->save();
                $changed !== [] && $audit->write('look.texts_changed', $front, null, ['fields' => array_values(array_intersect($changed, self::TEXTS))]);

                return $old !== $front->picture ? $old : null;
            });
        } catch (Throwable $e) {
            $new !== null && $store->drop($new['path']);

            throw $e;
        }

        $gone !== null && $store->drop($gone);

        return back()->with('note', __('seller.saved'));
    }

    /** Opens the shop as buyers will see it. The pass lasts an hour and only works for this shop. */
    public function preview(Request $request, Shop $shop): RedirectResponse
    {
        $member = $request->attributes->get('member');
        abort_unless($member instanceof Member && ($member->may(Permission::Design) || $member->may(Permission::Products) || $member->may(Permission::Settings)), 403);

        $look = $request->query('look');
        $offer = $request->query('offer');

        return redirect()->away(Preview::link(
            $shop,
            is_string($look) && in_array($look, ShopFront::LOOKS, true) ? $look : ShopFront::mine()->look,
            is_string($offer) ? $offer : null,
        ));
    }
}
