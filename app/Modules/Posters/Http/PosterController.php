<?php

namespace App\Modules\Posters\Http;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Models\Photo;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\PhotoStore;
use App\Modules\Design\Colour;
use App\Modules\Design\DesignRefused;
use App\Modules\Posters\Poster;
use App\Modules\Posters\SuggestLines;
use App\Modules\Shopfront\Card;
use App\Modules\Shopfront\Library;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shopfront\Models\ShopPicture;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Modules\Signs\Sketches;
use App\Modules\Signs\Subject;
use App\Modules\Writing\DayBook;
use App\Modules\Writing\Writer;
use App\Modules\Writing\WriterFailed;
use App\Support\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** A picture for an ad, made from a product. */
final class PosterController extends Controller
{
    private const FOUND = 20;

    private const NEWEST = 6;

    private const OWN = ['loom' => '#25357f', 'orchard' => '#1f6b3a', 'reading' => '#1c2226'];

    public function show(Request $request, Shop $shop, Writer $writer, DayBook $book, Sketches $sketches): Response
    {
        $wanted = $request->validate(['product' => ['nullable', 'integer', 'min:1', 'max:999999999999999999']])['product'] ?? null;
        $product = $wanted === null ? null : Poster::product((int) $wanted);
        $front = ShopFront::query()->firstOrFail();

        return Inertia::render('shopfront/poster', [
            'product' => $product === null ? null : Poster::facts($product),
            'newest' => $product === null ? $this->found('', self::NEWEST) : [],
            'sign' => [
                'name' => $shop->name, 'colour' => Colour::on('loom', $front->colour ?? self::OWN[$front->look] ?? self::OWN['loom'])->hex,
                'logo' => $front->logo === null ? null : ['url' => route('posters.logo', $shop, false), 'width' => $front->logo_width, 'height' => $front->logo_height],
            ],
            // How many times a line can be asked for today. Null: there is no writer.
            'writer' => $writer->isThere() ? $book->left() : null,
            'scenes' => $sketches->view(Subject::Ground),
        ]);
    }

    public function goods(Request $request, Shop $shop): JsonResponse
    {
        return response()->json($this->found((string) ($request->validate(['q' => ['nullable', 'string', 'max:60']])['q'] ?? ''), self::FOUND));
    }

    /** The photo from our own address: a browser gives no picture back that was drawn with one from elsewhere. */
    public function photo(Shop $shop, string $photo): StreamedResponse
    {
        return $this->file(Photo::query()->findOrFail((int) $photo)->path);
    }

    public function logo(Shop $shop): StreamedResponse
    {
        return $this->file(ShopFront::query()->firstOrFail()->logo ?? abort(404));
    }

    public function lines(Request $request, Shop $shop, SuggestLines $suggest, DayBook $book): JsonResponse
    {
        $product = Poster::product((int) $request->validate(['product' => ['required', 'integer', 'min:1', 'max:999999999999999999']])['product'])
            ?? throw ValidationException::withMessages(['writer' => __('posters.gone')]);
        $product->loadMissing('category');
        try {
            $lines = $suggest([
                'name' => $product->name, 'category' => (string) $product->category?->name, 'price_in_taka' => Money::show(Card::of($product)->price),
                'text_of_the_seller' => mb_substr((string) $product->description, 0, 1000),
            ], (int) $request->user()?->getAuthIdentifier());
        } catch (WriterFailed $e) {
            throw ValidationException::withMessages(['writer' => __("writing.why.$e->why")]);
        }

        return response()->json(['lines' => $lines, 'left' => $book->left()]);
    }

    /** Asks for two backgrounds. It takes credits, and the page waits for them. */
    public function draw(Request $request, Shop $shop, Sketches $sketches): RedirectResponse
    {
        $about = $request->validate(['about' => ['required', 'string', 'min:2', 'max:'.Sketches::LONG]], attributes: ['about' => __('ui.poster.scene_about')])['about'];
        $member = $request->attributes->get('member');
        try {
            $sketches->ask($member instanceof Member ? $member : abort(403), $about, what: Subject::Ground);
        } catch (DesignRefused $e) {
            throw ValidationException::withMessages(['about' => __('seller.sign_'.$e->reason, ['count' => Sketches::price()])]);
        }

        return back();
    }

    /** Asked before the picture is given to the seller. */
    public function check(Request $request, Shop $shop): JsonResponse
    {
        self::checked($request);

        return response()->json(['ok' => true]);
    }

    public function keep(Request $request, Shop $shop, Library $library): RedirectResponse
    {
        $file = $request->validate(['file' => ['required', 'file', 'max:8192']], attributes: ['file' => __('ui.photo')])['file'];
        self::checked($request);
        $kept = $library->add($file, whole: true) ?? throw ValidationException::withMessages(['file' => __('products.photo_wrong')]);

        // The page offers to make an ad with it.
        Inertia::flash('kept', ShopPicture::query()->where('path', $kept['path'])->value('id'));

        return back()->with('note', __('posters.kept'));
    }

    private static function checked(Request $request): Product
    {
        $typed = $request->validate([
            'product' => ['required', 'integer', 'min:1', 'max:999999999999999999'], 'seen' => ['required', 'string', 'max:40'], 'line' => ['nullable', 'string', 'max:'.Poster::LINE],
        ], attributes: ['line' => __('ui.poster.line')]);

        return Poster::check((int) $typed['product'], $typed['seen'], $typed['line'] ?? null);
    }

    private function file(string $path): StreamedResponse
    {
        $name = $path.'-'.PhotoStore::SIZES[0].'.webp';
        abort_unless(Storage::disk('photos')->exists($name), 404);

        return Storage::disk('photos')->response($name, 'picture.webp', ['Content-Type' => 'image/webp', 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=300']);
    }

    /** @return list<array{id: int, name: string, label: string, photo: string|null, price: int, from: bool}> */
    private function found(string $words, int $most): array
    {
        $words = trim($words);
        $found = Product::query()->where('status', 'live')->with(['photos', 'variants.level'])
            ->when($words !== '', fn (Builder $query) => $query->where('name', 'ilike', '%'.addcslashes($words, '%_\\').'%'))
            ->orderByDesc('id')->limit($most)->get();

        return array_values($found->map(function (Product $one): array {
            $card = Card::of($one);

            return ['id' => $one->id, 'name' => $one->name, 'label' => '', 'photo' => $one->photos->first()?->url(320), 'price' => $card->price, 'from' => $card->from];
        })->all());
    }
}
