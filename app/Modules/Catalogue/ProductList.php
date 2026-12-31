<?php

namespace App\Modules\Catalogue;

use App\Modules\Catalogue\Models\Product;
use App\Modules\Help\LookIn;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Rows;
use Illuminate\Support\Facades\DB;
use stdClass;

/** Products with the numbers a seller looks for, counted in one question to the database. */
final class ProductList
{
    /** Which products a tab shows. Written once, for the list and for its counts. */
    private const TABS = [
        'live' => "status = 'live'",
        'low' => "status = 'live' and low",
        'out' => "status = 'live' and out",
        'uncounted' => "status = 'live' and uncounted",
        'no_cost' => 'no_cost',
        'draft' => "status = 'draft'",
    ];

    public const PER_PAGE = 30;

    public function __construct(private readonly Tenant $tenant) {}

    public static function isTab(string $tab): bool
    {
        return isset(self::TABS[$tab]);
    }

    /** @return Paginator<int, Product> */
    public function page(string $tab, string $search): Paginator
    {
        $query = Product::query()->select(['products.*', 'n.*'])->joinSub($this->numbers(), 'n', 'n.product_id', '=', 'products.id')
            ->whereRaw(self::TABS[$tab]);

        if ($search !== '') {
            $like = LookIn::like($search);
            $query->where(fn (Builder $q) => $q->where('products.name', 'ilike', $like)
                ->orWhereHas('variants', fn (Builder $v) => $v->where('sku', 'ilike', $like))
                ->orWhereHas('tags', fn (Builder $tag) => $tag->where('name', 'ilike', $like)));
        }

        return $query->with(['photos', 'variants'])->orderByDesc('products.id')->simplePaginate(self::PER_PAGE)->withQueryString();
    }

    /** @return array<string, int> */
    public function counts(): array
    {
        $parts = [];
        foreach (self::TABS as $tab => $rule) {
            $parts[] = "count(*) filter (where $rule) as $tab";
        }

        $row = DB::query()->fromSub($this->numbers(), 'n')->join('products', 'products.id', '=', 'n.product_id')
            ->where('products.shop_id', $this->tenant->requireShopId())->whereNull('products.binned_at')->selectRaw(implode(', ', $parts))->first();

        return array_map(intval(...), (array) $row);
    }

    /**
     * Pieces sold in the last seven days.
     *
     * @param  array<int, int>  $products
     * @return array<int, int>
     */
    public function soldThisWeek(array $products): array
    {
        return DB::table('stock_moves as m')->join('variants as v', 'v.id', '=', 'm.variant_id')
            ->where('m.shop_id', $this->tenant->requireShopId())->where('m.kind', 'sold')
            ->where('m.created_at', '>=', now()->subDays(7))->whereIn('v.product_id', $products)
            ->groupBy('v.product_id')->selectRaw('v.product_id, -sum(m.change) as pieces')->get()
            ->mapWithKeys(fn (stdClass $row) => [(int) $row->product_id => (int) $row->pieces])->all();
    }

    private function numbers(): Rows
    {
        return DB::table('variants as v')->join('stock_levels as l', 'l.variant_id', '=', 'v.id')
            ->where('v.shop_id', $this->tenant->requireShopId())->where('v.active', true)
            ->groupBy('v.product_id')
            ->selectRaw(<<<'SQL'
                v.product_id, count(*) as kinds,
                min(coalesce(v.offer_price, v.price)) as price_from, max(coalesce(v.offer_price, v.price)) as price_to,
                sum(l.on_hand) as on_hand, sum(l.held) as held,
                round(min(l.unit_cost)) as cost_from, round(max(l.unit_cost)) as cost_to,
                bool_or(l.unit_cost is null) as no_cost, bool_or(not l.counted) as uncounted,
                bool_or(l.counted and v.low_at is not null and l.on_hand - l.held < v.low_at) as low,
                bool_and(l.counted and not v.sell_without_stock and l.on_hand - l.held <= 0) as out
            SQL);
    }
}
