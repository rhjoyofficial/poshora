<?php

namespace App\Modules\Shopfront\Http;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Models\Photo;
use App\Modules\Catalogue\PhotoStore;
use App\Modules\Shopfront\Library;
use App\Modules\Shopfront\Models\ShopPicture;
use App\Modules\Shops\Models\Shop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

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
    public function pick(Request $request, Shop $shop): JsonResponse
    {
        $before = $request->validate(['before' => ['nullable', 'integer', 'min:1', 'max:999999999999999999']])['before'] ?? null;
        $found = ShopPicture::query()->when($before !== null, fn (Builder $query) => $query->where('id', '<', $before))->orderByDesc('id')->limit(self::A_PAGE + 1)->get();

        return response()->json([
            'pictures' => $found->take(self::A_PAGE)->map(fn (ShopPicture $one) => ['id' => $one->id, 'url' => PhotoStore::url($one->path, 320)])->values()->all(),
            'more' => $found->count() > self::A_PAGE,
        ]);
    }

    /** The picture itself, for the logo or a product. They keep a copy, so each can be deleted without the other. */
    public function file(Shop $shop, string $picture): StreamedResponse
    {
        $name = ShopPicture::query()->findOrFail((int) $picture)->path.'-'.PhotoStore::SIZES[0].'.webp';
        abort_unless(Storage::disk('photos')->exists($name), 404);

        return Storage::disk('photos')->response($name, 'picture.webp', ['Content-Type' => 'image/webp', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=300']);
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
