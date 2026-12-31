<?php

namespace App\Modules\Reviews;

use Illuminate\Contracts\Pagination\Paginator;

/** What the page of a product says about its reviews. Hidden ones count in the average, and the page says how many there are. */
final class Stars
{
    private const PER_PAGE = 6;

    private function __construct(public readonly int $count, public readonly int $hidden, public readonly float $average) {}

    public static function of(int $productId): self
    {
        $row = Review::query()->toBase()->where('product_id', $productId)->where('state', '<>', 'held')
            ->selectRaw("count(*) as many, count(*) filter (where state = 'hidden') as hidden, coalesce(avg(stars), 0) as average")->first();

        return new self((int) ($row->many ?? 0), (int) ($row->hidden ?? 0), round((float) ($row->average ?? 0), 1));
    }

    /** @return Paginator<int, Review> */
    public static function shown(int $productId): Paginator
    {
        return Review::query()->with('order:id,shop_id,state')->where('product_id', $productId)->where('state', 'shown')->orderByDesc('id')
            ->simplePaginate(self::PER_PAGE, pageName: 'reviews')->withQueryString()->fragment('reviews');
    }
}
