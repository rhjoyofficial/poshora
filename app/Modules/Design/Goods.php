<?php

namespace App\Modules\Design;

use App\Modules\Catalogue\Models\Category;
use App\Modules\Catalogue\Models\Product;

/** The categories and products of this shop that a design may name. */
final class Goods
{
    public function category(mixed $id): int
    {
        return is_int($id) && Category::query()->whereKey($id)->exists() ? $id : throw new DesignRefused('category');
    }

    /** @return list<int> in the order they were named */
    public function products(mixed $ids): array
    {
        $ids = is_array($ids) ? array_values(array_unique(array_filter($ids, is_int(...)))) : [];
        if ($ids === [] || count($ids) > Design::CHOSEN) {
            throw new DesignRefused('chosen');
        }
        $there = Product::query()->whereIn('id', $ids)->pluck('id')->all();
        $ids = array_values(array_filter($ids, fn (int $id) => in_array($id, $there, true)));

        return $ids === [] ? throw new DesignRefused('chosen') : $ids;
    }
}
