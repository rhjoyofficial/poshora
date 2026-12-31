<?php

namespace App\Modules\Shopfront;

use App\Modules\Catalogue\Models\Category;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Design\Design;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Products as buyers may see them: live ones with something in use, and nothing else.
 *
 * @phpstan-import-type Shown from Design
 */
final class Shelf
{
    public const PER_PAGE = 24;

    /** How many of a group are looked through for the best ones to begin with. */
    public const LOOK_THROUGH = 30;

    /**
     * The products for each group on a page, asked for all together.
     *
     * @param  list<Shown>  $groups
     * @return list<array{products: Collection<int, Product>, more: bool}> of the newest and of a category up to LOOK_THROUGH
     */
    public function groups(array $groups): array
    {
        $kinds = array_filter(array_column($groups, 'category'));
        $chosen = array_merge(...array_column($groups, 'products'));
        $order = 'order by can_buy desc, id desc';
        $places = DB::query()->fromSub(
            DB::query()->fromSub($this->inOrder(['id', 'category_id'])->reorder()->setEagerLoads([]), 'p')
                ->selectRaw("id, category_id, row_number() over ($order) as place, row_number() over (partition by category_id $order) as place_in_kind"), 'q',
        )->where('place', '<=', self::LOOK_THROUGH + 1)
            ->when($kinds !== [], fn ($query) => $query->orWhere(fn ($of) => $of->whereIn('category_id', $kinds)->where('place_in_kind', '<=', self::LOOK_THROUGH + 1)))
            ->orderBy('place')->get();
        $ids = $places->pluck('id');
        $products = $this->products()->whereIn('id', $ids->merge($chosen)->unique())->get()->keyBy('id');

        return array_map(function (array $group) use ($places, $products): array {
            $ids = match ($group['which']) {
                'chosen' => collect($group['products']),
                'category' => $places->where('category_id', $group['category'])->pluck('id'),
                'newest' => $places->where('place', '<=', self::LOOK_THROUGH + 1)->pluck('id'),
            };
            $found = $ids->map(fn (int $id) => $products->get($id))->filter()->values();
            $most = $group['which'] === 'chosen' ? $found->count() : self::LOOK_THROUGH;

            return ['products' => new Collection($found->take($most)->all()), 'more' => $group['which'] === 'chosen' ? $places->count() > $found->count() : $found->count() > $group['many']];
        }, $groups);
    }

    public function find(int $id): ?Product
    {
        return $this->products()->with('category')->whereKey($id)->first();
    }

    /** @return Paginator<int, Product> */
    public function search(string $words, ?int $category): Paginator
    {
        $query = $this->inOrder();

        if ($words !== '') {
            $query->where('name', 'ilike', '%'.addcslashes($words, '%_\\').'%');
        }
        if ($category !== null) {
            $query->where('category_id', $category);
        }

        return $query->simplePaginate(self::PER_PAGE)->withQueryString();
    }

    /** @return Collection<int, Category> only the ones with something to show */
    public function categories(): Collection
    {
        return Category::query()
            ->whereIn('id', Product::query()->select('category_id')->where('status', 'live')->whereHas('variants'))
            ->orderBy('position')->orderBy('id')->limit(30)->get();
    }

    /**
     * @param  list<string>  $columns
     * @return Builder<Product> what can be bought first, then the newest; the same rule as Variant::free()
     */
    private function inOrder(array $columns = ['*']): Builder
    {
        return $this->products()->select($columns)
            ->withExists(['variants as can_buy' => fn (Builder $sizes) => $sizes->where(fn (Builder $size) => $size
                ->where('sell_without_stock', true)
                ->orWhereHas('level', fn (Builder $level) => $level->where('counted', true)->whereColumn('on_hand', '>', 'held')))])
            ->orderByDesc('can_buy')->orderByDesc('id');
    }

    /** @return Builder<Product> */
    private function products(): Builder
    {
        return Product::query()->where('status', 'live')->whereHas('variants')->with(['photos', 'variants.level']);
    }
}
