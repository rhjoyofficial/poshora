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

        return array_values(array_map(fn (int $id, int $count) => [
            'id' => $id, 'product_id' => $sizes->findOrFail($id)->product_id, 'name' => $sizes->findOrFail($id)->product->name, 'label' => $sizes->findOrFail($id)->label(), 'orders' => $count,
        ], array_keys($orders), $orders));
    }
}
