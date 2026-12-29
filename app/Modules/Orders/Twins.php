<?php

namespace App\Modules\Orders;

use Illuminate\Support\Facades\DB;

/** The same phone and the same product twice within a day, most often one buyer who tapped again. */
final class Twins
{
    /**
     * @param  list<int>  $orderIds
     * @return array<int, list<array{id: int, number: int}>> only orders that have a twin
     */
    public static function of(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $rows = DB::table('orders as o')
            ->join('orders as t', fn ($join) => $join->on('t.shop_id', '=', 'o.shop_id')->on('t.phone', '=', 'o.phone')->on('t.id', '<>', 'o.id'))
            ->whereIn('o.id', $orderIds)
            ->where('o.state', '<>', 'cancelled')->where('t.state', '<>', 'cancelled')
            ->whereRaw("t.created_at between o.created_at - interval '24 hours' and o.created_at + interval '24 hours'")
            ->whereExists(fn ($same) => $same->from('order_lines as a')
                ->join('variants as av', 'av.id', '=', 'a.variant_id')
                ->join('variants as bv', 'bv.product_id', '=', 'av.product_id')
                ->join('order_lines as b', 'b.variant_id', '=', 'bv.id')
                ->whereColumn('a.order_id', 'o.id')->whereColumn('b.order_id', 't.id'))
            ->orderBy('o.id')->orderBy('t.id')->limit(500)
            ->get(['o.id as of', 't.id', 't.number']);

        $twins = [];
        foreach ($rows as $row) {
            $twins[(int) $row->of][] = ['id' => (int) $row->id, 'number' => (int) $row->number];
        }

        return $twins;
    }
}
