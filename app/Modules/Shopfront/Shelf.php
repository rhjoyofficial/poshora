<?php

namespace App\Modules\Shopfront;

use App\Modules\Catalogue\Models\Category;
use App\Modules\Catalogue\Models\Product;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/** Products as buyers may see them: live ones with something in use, and nothing else. */
final class Shelf
{
    public const PER_PAGE = 24;

    /** @return Collection<int, Product> */
    public function newest(int $most): Collection
    {
        return $this->products()->orderByDesc('id')->limit($most)->get();
    }

    public function find(int $id): ?Product
    {
        return $this->products()->with('category')->whereKey($id)->first();
    }

    /** @return Paginator<int, Product> */
    public function search(string $words, ?int $category): Paginator
    {
        $query = $this->products()->orderByDesc('id');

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

    /** @return Builder<Product> */
    private function products(): Builder
    {
        return Product::query()->where('status', 'live')->whereHas('variants')->with(['photos', 'variants.level']);
    }
}
