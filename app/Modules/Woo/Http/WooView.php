<?php

namespace App\Modules\Woo\Http;

use App\Modules\Catalogue\Models\Variant;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Woo\Models\WooGood;
use App\Modules\Woo\Models\WooOrder;
use App\Modules\Woo\Models\WooShop;
use App\Modules\Woo\TheirOrder;
use App\Modules\Woo\WooStock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use stdClass;

/** What the seller sees of the joined shop. */
final class WooView
{
    public const TABS = ['open', 'changes', 'empties', 'trouble', 'all'];

    private const SHOWN = 30;

    private const PAGE = 40;

    /** For each list of goods, which rows are in it. */
    private const ONLY = [
        'open' => 'variant_id is null', 'changes' => 'kept and there is distinct from wanted', 'empties' => 'kept and wanted = 0 and there is distinct from 0',
        'trouble' => 'kept and trouble', 'all' => 'true',
    ];

    /** @return array<string, mixed> */
    public function shop(WooShop $shop): array
    {
        return [
            'address' => $shop->address, 'state' => $shop->state, 'fault' => $shop->fault, 'stock_on' => $shop->stock_on, 'listed' => $shop->listed_at !== null,
            'answered_at' => $shop->answered_at?->toIso8601String(), 'fails' => $shop->fails > 0, 'was_joined' => $shop->first_after !== null,
        ];
    }

    /** @return array<string, int> */
    public function counts(WooShop $shop): array
    {
        $sums = implode(', ', array_map(fn (string $tab) => 'count(*) filter (where '.self::ONLY[$tab].") as $tab", self::TABS));
        $row = (array) DB::selectOne('with numbers as ('.WooStock::NUMBERS.") select $sums from numbers", WooStock::of($shop));

        return array_map(intval(...), $row);
    }

    /** @return array{rows: list<array<string, mixed>>, more: bool} */
    public function goods(WooShop $shop, string $tab, int $page): array
    {
        $rows = DB::select('with numbers as ('.WooStock::NUMBERS.') select * from numbers where '.self::ONLY[$tab].' order by product desc, kind limit :most offset :from',
            [...WooStock::of($shop), 'most' => self::PAGE + 1, 'from' => ($page - 1) * self::PAGE]);
        $ours = Variant::query()->with('product.photos')->whereKey(array_filter(array_column($rows, 'variant_id')))->get()->keyBy('id');

        return ['more' => count($rows) > self::PAGE, 'rows' => array_values(array_map(function (stdClass $row) use ($ours): array {
            $one = $row->variant_id === null ? null : $ours->get($row->variant_id);

            return [
                'id' => (int) $row->id, 'name' => $row->name, 'code' => $row->sku, 'there' => $row->there, 'here' => $row->kept ? $row->wanted : null, 'trouble' => $row->kept && $row->trouble,
                'ours' => $one === null ? null : ['name' => $one->product->name, 'label' => $one->label(), 'photo' => $one->product->photos->first()?->url(320)],
            ];
        }, array_slice($rows, 0, self::PAGE)))];
    }

    /** @return array{count: int, rows: list<array<string, mixed>>} */
    public function waiting(WooShop $shop): array
    {
        $all = self::waits($shop);
        $rows = (clone $all)->orderByDesc('number')->limit(self::SHOWN)->get();
        $names = WooGood::query()->whereKey($rows->pluck('missing')->flatten()->unique()->all())->pluck('name', 'id');

        return ['count' => $all->count(), 'rows' => array_values($rows->map(fn (WooOrder $row) => [
            'id' => $row->id, 'shown' => $row->shown, 'total' => $row->total, 'why' => $row->why, 'there' => $row->there, 'paid' => $row->paid, 'at' => $row->created_at?->toIso8601String(),
            'missing' => array_values(array_unique(array_filter(array_map(fn (int $id) => $names->get($id), $row->missing)))), 'url' => self::url($row),
        ])->all())];
    }

    /** @return list<array{id: int, number: int, shown: string}> ended there, and still on its way here */
    public function ended(WooShop $shop): array
    {
        $rows = self::stillOpen($shop)->orderByDesc('number')->limit(self::SHOWN)->get(['order_id', 'shown']);
        $ours = Order::query()->whereKey($rows->pluck('order_id')->all())->pluck('number', 'id');

        return array_values($rows->map(fn (WooOrder $row) => ['id' => (int) $row->order_id, 'number' => (int) $ours->get($row->order_id), 'shown' => $row->shown])->all());
    }

    /** @return array{waits: int, ended: int, stopped: bool}|null for the first page of the day */
    public static function today(): ?array
    {
        $shop = WooShop::isOffered() ? WooShop::mine() : null;

        return $shop === null ? null : ['waits' => self::waits($shop)->count(), 'ended' => self::stillOpen($shop)->count(), 'stopped' => $shop->state === 'stopped'];
    }

    /** @return array<string, mixed>|null what their shop says about an order of ours */
    public static function order(Order $order): ?array
    {
        $row = $order->source === 'woo' ? WooOrder::query()->where('order_id', $order->id)->first() : null;

        return $row === null ? null : ['shown' => $row->shown, 'there' => $row->there, 'paid' => $row->paid, 'url' => self::url($row), 'ended' => in_array($row->there, TheirOrder::NOTHING, true)];
    }

    /** @return Builder<WooOrder> */
    private static function waits(WooShop $shop): Builder
    {
        return WooOrder::query()->where('address', $shop->address)->where('state', 'waits')->whereNotIn('there', TheirOrder::NOTHING);
    }

    /** @return Builder<WooOrder> */
    private static function stillOpen(WooShop $shop): Builder
    {
        return WooOrder::query()->where('address', $shop->address)->where('state', 'made')->whereIn('there', TheirOrder::NOTHING)
            ->whereIn('order_id', Order::query()->select('id')->where('source', 'woo')->whereIn('state', [OrderState::New, OrderState::Confirmed, OrderState::Packed]));
    }

    private static function url(WooOrder $row): string
    {
        return "$row->address/wp-admin/post.php?post=$row->number&action=edit";
    }
}
