<?php

namespace App\Modules\Catalogue\Http;

use App\Http\Controllers\Controller;
use App\Modules\Catalogue\Actions\SaveProduct;
use App\Modules\Catalogue\Models\Category;
use App\Modules\Catalogue\Models\Photo;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Catalogue\ProductList;
use App\Modules\Orders\Models\Tag;
use App\Modules\Shops\Enums\Permission;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Modules\Writing\DayBook;
use App\Modules\Writing\Writer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class ProductController extends Controller
{
    public function __construct(private readonly Writer $writer, private readonly DayBook $book) {}

    public function index(Request $request, ProductList $list): Response
    {
        $costs = self::member($request)->may(Permission::Costs);
        $tab = is_string($request->query('tab')) ? $request->query('tab') : 'live';
        $tab = ProductList::isTab($tab) && ($costs || $tab !== 'no_cost') ? $tab : 'live';
        $search = self::searched($request);

        $page = $list->page($tab, $search);
        $sold = $list->soldThisWeek(array_map(fn (Product $p) => $p->id, $page->items()));
        $counts = $list->counts();

        if (! $costs) {
            unset($counts['no_cost']);
        }

        return Inertia::render('catalogue/products', [
            'tab' => $tab,
            'search' => $search,
            'counts' => $counts,
            'products' => array_map(fn (Product $p) => $this->line($p, $sold[$p->id] ?? 0, $costs), $page->items()),
            'before' => $page->previousPageUrl(),
            'after' => $page->nextPageUrl(),
        ]);
    }

    public function create(Request $request): Response
    {
        return $this->form($request, null);
    }

    public function edit(Request $request, Shop $shop, int $product): Response
    {
        return $this->form($request, Product::query()->with(['photos', 'variants.level', 'category', 'tags'])->findOrFail($product));
    }

    public function store(ProductForm $form, Shop $shop, SaveProduct $save): RedirectResponse
    {
        $product = $save($form, self::member($form));

        return redirect()->route('products', ['shop' => $shop, 'tab' => $product->status])
            ->with('note', __('products.saved', ['name' => $product->name]));
    }

    public function update(ProductForm $form, Shop $shop, int $product, SaveProduct $save): RedirectResponse
    {
        $saved = $save($form, self::member($form), $product);

        return redirect()->route('products', ['shop' => $shop, 'tab' => $saved->status])
            ->with('note', __('products.saved', ['name' => $saved->name]));
    }

    private function form(Request $request, ?Product $product): Response
    {
        $member = self::member($request);
        $costs = $member->may(Permission::Costs);

        return Inertia::render('catalogue/product', [
            'categories' => Category::query()->orderBy('name')->pluck('name'),
            'tags' => Tag::query()->where('kind', 'product')->orderByRaw('lower(name)')->pluck('name'),
            'isOwner' => $member->role === Role::Owner,
            // How many texts are left today. Null = there is no writer.
            'writer' => $this->writer->isThere() ? $this->book->left() : null,
            'product' => $product === null ? null : [
                'id' => $product->id,
                'name' => $product->name,
                'description' => $product->description,
                'category' => $product->category?->name,
                'tags' => $product->tags->pluck('name'),
                'status' => $product->status,
                'version' => $product->version,
                'claims' => $product->openClaims(),
                'option1_name' => $product->option1_name,
                'option2_name' => $product->option2_name,
                'sell_without_stock' => $product->variants->contains('sell_without_stock', true),
                'photos' => $product->photos->map(fn (Photo $photo) => ['id' => $photo->id, 'url' => $photo->url(320)]),
                'variants' => $product->variants->map(fn (Variant $v) => [
                    'id' => $v->id, 'option1' => $v->option1, 'option2' => $v->option2, 'sku' => $v->sku,
                    'price' => $v->price, 'offer_price' => $v->offer_price, 'grams' => $v->grams,
                    'on_hand' => $v->level->on_hand, 'counted' => $v->level->counted,
                    ...($costs ? ['cost' => $v->level->cost()] : []),
                ]),
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function line(Product $product, int $sold, bool $costs): array
    {
        $number = fn (string $key): int => (int) $product->getAttribute($key);

        return [
            'id' => $product->id,
            'name' => $product->name,
            'photo' => $product->photos->first()?->url(320),
            'kinds' => $number('kinds'),
            'options' => $product->variants->take(4)->map(fn (Variant $v) => $v->label())->filter()->values(),
            'option' => $product->option1_name,
            'price' => [$number('price_from'), $number('price_to')],
            'on_hand' => $number('on_hand'),
            'held' => $number('held'),
            'sold' => $sold,
            'state' => match (true) {
                $product->status === 'draft' => 'draft',
                (bool) $product->getAttribute('uncounted') => 'uncounted',
                (bool) $product->getAttribute('out') => 'out',
                (bool) $product->getAttribute('low') => 'low',
                default => 'live',
            },
            ...($costs ? ['cost' => $product->getAttribute('cost_from') === null ? null : [$number('cost_from'), $number('cost_to')]] : []),
        ];
    }

    /** An address bar can send a list here instead of a text. */
    public static function searched(Request $request): string
    {
        return is_string($request->query('q')) ? mb_substr(trim($request->query('q')), 0, 60) : '';
    }

    private static function member(Request $request): Member
    {
        $member = $request->attributes->get('member');
        abort_unless($member instanceof Member, 403);

        return $member;
    }
}
