<?php

namespace App\Modules\Shopfront\Http;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Models\Photo;
use App\Modules\Catalogue\PhotoStore;
use App\Modules\Shopfront\Library;
use App\Modules\Shopfront\Models\ShopPicture;
use App\Modules\Shops\Models\Shop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** All pictures of a shop on one page. */
final class LibraryController extends Controller
{
    private const A_PAGE = 48;

    public function index(Shop $shop): Response
    {
        $used = Library::used();

        return Inertia::render('shopfront/library', [
            'pictures' => ShopPicture::query()->orderByDesc('id')->simplePaginate(self::A_PAGE)->through(fn (ShopPicture $one) => [
                'id' => $one->id, 'url' => PhotoStore::url($one->path, 320), 'large' => PhotoStore::url($one->path, 1200), 'width' => $one->width, 'height' => $one->height, 'places' => $used[$one->path] ?? [],
            ]),
            'products' => Photo::query()->count(),
        ]);
    }

    /** What can be picked from while the looks are changed. */
    public function pick(Shop $shop): JsonResponse
    {
        return response()->json(ShopPicture::query()->orderByDesc('id')->limit(self::A_PAGE)->get()
            ->map(fn (ShopPicture $one) => ['id' => $one->id, 'url' => PhotoStore::url($one->path, 320)])->all());
    }

    public function add(Request $request, Shop $shop, Library $library): RedirectResponse
    {
        $file = $request->validate(['file' => ['required', 'file', 'max:8192']], attributes: ['file' => __('ui.photo')])['file'];
        $library->add($file) ?? throw ValidationException::withMessages(['file' => __('products.photo_wrong')]);

        return back()->with('note', __('seller.picture_added'));
    }

    public function drop(Shop $shop, string $picture, Library $library): RedirectResponse
    {
        $one = ShopPicture::query()->findOrFail((int) $picture);
        if (! $library->delete($one)) {
            throw ValidationException::withMessages(['picture' => __('seller.picture_used')]);
        }

        return back()->with('note', __('seller.picture_gone'));
    }
}
