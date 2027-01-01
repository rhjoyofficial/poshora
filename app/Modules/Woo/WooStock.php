<?php

namespace App\Modules\Woo;

use App\Modules\Woo\Models\WooGood;
use App\Modules\Woo\Models\WooShop;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Keeps the number of free pieces in their shop the same as here. The number is counted here,
 * because packing, returns and counting happen here.
 *
 * Free there is what is free here, less what was sold there and is not held here yet: orders that
 * nobody confirmed, and orders that wait. Call it only after everything that was sold there has been read.
 */
final class WooStock
{
    private const AT_ONCE = 50;

    /** So many products may refuse our numbers before it is their whole site. */
    private const BAD = 3;

    /** Somebody can type a number over there. So each one is sent again after a day. */
    private const AGAIN_HOURS = 24;

    /**
     * All goods of their shop, each with the number that should stand there. Not "kept" is what is not
     * ours, what is not counted here, and what may be sold without stock: that is left alone.
     */
    public const NUMBERS = <<<'SQL'
        with fresh as (select l.variant_id, sum(l.quantity) as pieces from orders o join order_lines l on l.order_id = o.id
                        where o.source = 'woo' and o.state = 'new' and o.binned_at is null group by 1),
             waits as (select g.key::bigint as variant_id, sum(g.value::bigint) as pieces from woo_orders w cross join lateral jsonb_each_text(w.goods) g
                        where w.state = 'waits' and w.address = :address and not w.there = any (string_to_array(:nothing, ','))
                          and w.created_at > now() - interval '30 days' group by 1)
        select g.*, coalesce(v.active and s.counted and not v.sell_without_stock, false) as kept,
               greatest(0, s.on_hand - s.held - coalesce(f.pieces, 0) - coalesce(w.pieces, 0))::integer as wanted
          from woo_goods g left join variants v on v.id = g.variant_id left join stock_levels s on s.variant_id = v.id
          left join fresh f on f.variant_id = v.id left join waits w on w.variant_id = v.id
         where g.address = :address2
        SQL;

    public function __construct(private readonly WooLine $line) {}

    /** Something happened to an order there, and that can have changed their number. */
    public function touched(WooShop $shop, TheirOrder $their): void
    {
        foreach ($their->touches() as [$product, $kind]) {
            WooGood::query()->where(['address' => $shop->address, 'product' => $product, 'kind' => $kind])->whereNotNull('sent')->update(['sent' => null]);
        }
    }

    /** @throws WooFailed */
    public function send(WooShop $shop): void
    {
        $rows = $this->wanted($shop);
        $simple = array_filter($rows, fn (stdClass $row) => (int) $row->kind === 0);
        foreach (array_chunk($simple, self::AT_ONCE) as $some) {
            $this->put($shop, 'products/batch', $some, 'product');
        }
        $sized = [];
        $bad = 0;
        foreach ($rows as $row) {
            (int) $row->kind === 0 || $sized[(int) $row->product][] = $row;
        }
        foreach ($sized as $product => $sizes) {
            foreach (array_chunk($sizes, self::AT_ONCE) as $some) {
                try {
                    $this->put($shop, "products/$product/variations/batch", $some, 'kind');
                } catch (WooFailed $e) {
                    // The product was deleted there, or only this one gives no good answer. The others go on.
                    if ($e->why === 'gone') {
                        $this->note($some, []);
                    } elseif (++$bad < self::BAD) {
                        // Not written down as sent, so it goes again with the next round.
                        WooGood::query()->whereKey(array_map(fn (stdClass $row) => (int) $row->id, $some))->update(['trouble' => true]);
                    } else {
                        throw $e;
                    }
                }
            }
        }
    }

    /**
     * @param  list<stdClass>  $rows
     * @param  'product'|'kind'  $by
     *
     * @throws WooFailed
     */
    private function put(WooShop $shop, string $path, array $rows, string $by): void
    {
        $said = $this->line->ask($shop, 'POST', $path, ['_fields' => 'update'], [
            'update' => array_map(fn (stdClass $row) => ['id' => (int) $row->$by, 'manage_stock' => true, 'stock_quantity' => (int) $row->wanted], $rows),
        ]);
        $now = [];
        foreach (is_array($said['update'] ?? null) ? $said['update'] : [] as $one) {
            if (is_array($one) && is_int($one['id'] ?? null) && is_numeric($one['stock_quantity'] ?? null) && abs((float) $one['stock_quantity']) < 1_000_000_000) {
                $now[$one['id']] = (int) $one['stock_quantity'];
            }
        }
        $this->note($rows, array_filter(array_combine(array_map(fn (stdClass $row) => (int) $row->id, $rows), array_map(fn (stdClass $row) => $now[(int) $row->$by] ?? null, $rows)), is_int(...)));
    }

    /**
     * @param  list<stdClass>  $rows
     * @param  array<int, int>  $now  what they say they have now, by our row
     */
    private function note(array $rows, array $now): void
    {
        foreach ($rows as $row) {
            $there = $now[(int) $row->id] ?? null;
            WooGood::query()->whereKey((int) $row->id)->update([
                'sent' => (int) $row->wanted, 'sent_at' => DB::raw('now()'), 'trouble' => $there !== (int) $row->wanted, ...($there === null ? [] : ['there' => $there]),
            ]);
        }
    }

    /**
     * What is different from what they have.
     *
     * @return list<stdClass>
     */
    private function wanted(WooShop $shop): array
    {
        return array_values(DB::select('with numbers as ('.self::NUMBERS.') select id, product, kind, wanted from numbers
            where kept and (sent is distinct from wanted or sent_at < now() - make_interval(hours => :hours)) order by product, kind limit 2000', [...self::of($shop), 'hours' => self::AGAIN_HOURS]));
    }

    /** @return array<string, string> what NUMBERS asks for */
    public static function of(WooShop $shop): array
    {
        return ['address' => $shop->address, 'address2' => $shop->address, 'nothing' => implode(',', TheirOrder::NOTHING)];
    }
}
