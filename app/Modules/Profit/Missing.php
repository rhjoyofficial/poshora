<?php

namespace App\Modules\Profit;

use App\Modules\Catalogue\Models\Variant;
use App\Modules\Stock\Models\Move;

/** What has to be known before some orders can count. */
final class Missing
{
    /** So many orders are shown and can be filled in at once. */
    public const MOST = 100;

    public function __construct(private readonly Facts $facts) {}

    /** How many first prices can be looked at again. */
    private const FILLED = 30;

    /** A typed price is the first one when goods had left before it and no other price stood there. A purchase that went back whole left none. */
    private const FIRST = <<<'SQL'
        kind = 'cost' and ref_type is null
        and exists (select 1 from stock_moves e where e.shop_id = stock_moves.shop_id and e.variant_id = stock_moves.variant_id and e.id < stock_moves.id and e.kind in ('sold','damaged','lost'))
        and not exists (select 1 from stock_moves e where e.shop_id = stock_moves.shop_id and e.variant_id = stock_moves.variant_id and e.id < stock_moves.id and e.kind in ('opening','bought','cost') and (e.unit_cost is not null or e.total_cost is not null)
            and not (e.kind = 'bought' and e.ref_type = 'purchase' and e.change <= (select coalesce(sum(-b.change), 0) from stock_moves b
                where b.shop_id = e.shop_id and b.variant_id = e.variant_id and b.kind = 'sent_back' and b.ref_type = 'purchase' and b.ref_id = e.ref_id)))
        SQL;

    public function firstPrice(int $move): ?Move
    {
        return Move::query()->whereKey($move)->whereRaw(self::FIRST)->first();
    }

    /** @return list<array{id: int, name: string, label: string, cost: int}> first prices that count for earlier sales, the newest first */
    public function filled(): array
    {
        $rows = Move::query()->whereRaw(self::FIRST)->orderByDesc('id')->limit(self::FILLED)->get();
        $right = Move::query()->where(['kind' => 'cost', 'ref_type' => 'cost'])->whereIn('ref_id', $rows->pluck('id'))->orderBy('id')->pluck('unit_cost', 'ref_id');
        $sizes = Variant::query()->with('product')->whereKey($rows->pluck('variant_id'))->get()->keyBy('id');

        return array_values($rows->map(fn (Move $row) => [
            'id' => $row->id, 'name' => $sizes->findOrFail($row->variant_id)->product->name, 'label' => $sizes->findOrFail($row->variant_id)->label(), 'cost' => (int) ($right[$row->id] ?? $row->unit_cost),
        ])->all());
    }

    /** @return list<array{id: int, number: int, total: int, refused: bool}> orders of which nobody has said what the courier took */
    public function charges(Period $in): array
    {
        return array_map(
            fn (object $row) => ['id' => (int) $row->id, 'number' => (int) $row->number, 'total' => (int) $row->total, 'refused' => (bool) $row->refused],
            $this->facts->orders($in, 'select id, number, total, refused from known where charge is null and (refused or cost is not null) order by number limit '.self::MOST),
        );
    }

    /** @return list<array{id: int, product_id: int, name: string, label: string, orders: int}> sizes whose cost price is not written */
    public function sizes(Period $in): array
    {
        $rows = $this->facts->orders($in, <<<'SQL'
            select p.variant_id, count(distinct p.order_id) as orders from pieces p join known k on k.id = p.order_id
             where p.unknown and not k.refused group by p.variant_id
            SQL);
        $orders = [];
        foreach ($rows as $row) {
            $orders[(int) $row->variant_id] = (int) $row->orders;
        }
        $broken = Move::query()->whereIn('kind', ['damaged', 'lost'])->whereNull('worth')
            ->where('created_at', '>=', $in->from)->where('created_at', '<', $in->to)->distinct()->pluck('variant_id');
        foreach ($broken as $id) {
            $orders[(int) $id] ??= 0;
        }
        arsort($orders);

        $sizes = Variant::query()->with('product')->whereKey(array_keys($orders))->get()->keyBy('id');

        return array_map(fn (int $id, int $count) => [
            'id' => $id, 'product_id' => $sizes->findOrFail($id)->product_id, 'name' => $sizes->findOrFail($id)->product->name, 'label' => $sizes->findOrFail($id)->label(), 'orders' => $count,
        ], array_keys($orders), $orders);
    }
}
