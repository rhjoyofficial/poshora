<?php

namespace App\Modules\Shopfront\Http;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Shopfront\Models\LandingPage;
use App\Modules\Shops\Models\Shop;
use App\Support\Audit\AuditLog;
use App\Support\Stamp;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

final class LandingController extends Controller
{
    private const FIELDS = ['product_id', 'slug', 'headline', 'body', 'live'];

    /** More than this in one list is no help to anybody. */
    private const MOST_PRODUCTS = 500;

    public function create(Shop $shop): Response
    {
        return $this->form($shop, null);
    }

    public function edit(Shop $shop, int $landing): Response
    {
        return $this->form($shop, LandingPage::query()->with('product:id,name')->findOrFail($landing));
    }

    public function store(Request $request, Shop $shop, AuditLog $audit): RedirectResponse
    {
        $new = $this->read($request);

        return $this->done($this->once(fn () => DB::transaction(function () use ($new, $audit): LandingPage {
            $page = LandingPage::query()->create($new);
            $audit->write('landing.added', $page, null, $page->only(['slug', 'headline', 'live']));

            return $page;
        })), $shop);
    }

    public function update(Request $request, Shop $shop, int $landing, AuditLog $audit): RedirectResponse
    {
        $new = $this->read($request);

        return $this->done($this->once(fn () => DB::transaction(function () use ($request, $landing, $new, $audit): LandingPage {
            $page = LandingPage::query()->lockForUpdate()->findOrFail($landing);
            Stamp::check($page, self::FIELDS, $request->input('seen'));
            $before = $page->only(['slug', 'live']);
            $page->fill($new);
            $changed = array_keys($page->getDirty());
            $page->save();
            $changed !== [] && $audit->write('landing.changed', $page, $before, [...$page->only(['slug', 'live']), 'fields' => $changed]);

            return $page;
        })), $shop);
    }

    /** Orders that came through it stay; only their link to the page is cleared. */
    public function remove(Shop $shop, int $landing, AuditLog $audit): RedirectResponse
    {
        DB::transaction(function () use ($landing, $audit): void {
            $page = LandingPage::query()->lockForUpdate()->findOrFail($landing);
            $audit->write('landing.removed', $page, $page->only(['slug', 'headline']));
            $page->delete();
        });

        return redirect()->route('offers', $shop)->with('note', __('seller.page_removed'));
    }

    private function form(Shop $shop, ?LandingPage $page): Response
    {
        $products = Product::query()->where('status', 'live')->orderBy('name')->limit(self::MOST_PRODUCTS)->get(['id', 'name']);

        if ($page !== null && ! $products->contains('id', $page->product_id)) {
            $products->prepend($page->product);
        }

        return Inertia::render('shopfront/landing', [
            'products' => $products->map(fn (Product $product) => ['id' => $product->id, 'name' => $product->name])->values(),
            'start' => $shop->address().'/offer/',
            'page' => $page === null ? null : [
                'id' => $page->id, 'product_id' => $page->product_id, 'slug' => $page->slug, 'headline' => $page->headline,
                'body' => $page->body ?? '', 'live' => $page->live, 'seen' => Stamp::of($page, self::FIELDS),
            ],
        ]);
    }

    private function done(LandingPage $page, Shop $shop): RedirectResponse
    {
        return redirect()->route('offers', $shop)->with('note', __('products.saved', ['name' => $page->headline]));
    }

    /** @param callable(): LandingPage $save */
    private function once(callable $save): LandingPage
    {
        try {
            return $save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['slug' => __('seller.slug_taken')]);
        }
    }

    /** @return array{product_id: int, slug: string, headline: string, body: string|null, live: bool} */
    private function read(Request $request): array
    {
        $typed = $request->validate([
            'product_id' => ['required', 'integer', 'min:1', 'max:999999999999999999'],
            'headline' => ['required', 'string', 'min:2', 'max:80'],
            'body' => ['nullable', 'string', 'max:2000'],
            'slug' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/D'],
            'live' => ['required', 'boolean'],
        ], ['slug.regex' => __('seller.slug_shape')], [
            'product_id' => __('ui.col_product'), 'headline' => __('ui.landing_headline'), 'body' => __('ui.p_text'), 'slug' => __('ui.landing_slug'),
        ]);

        // Another shop's product is not found here, so its name cannot leak.
        if (! Product::query()->whereKey($typed['product_id'])->exists()) {
            throw ValidationException::withMessages(['product_id' => __('seller.product_gone')]);
        }

        return [
            'product_id' => (int) $typed['product_id'], 'slug' => $typed['slug'], 'headline' => $typed['headline'],
            'body' => $typed['body'] ?? null, 'live' => (bool) $typed['live'],
        ];
    }
}
