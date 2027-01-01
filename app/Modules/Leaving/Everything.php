<?php

namespace App\Modules\Leaving;

use Generator;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * What a shop takes along. The list of tables is read from the database, so a
 * table that is added later comes along by itself.
 */
final class Everything
{
    /** Keys to other companies and secret addresses. They open doors, and are of no use in a file. */
    public const SECRET = [
        'ad_accounts' => ['secret'], 'maker_accounts' => ['secret'], 'made_ads' => ['once_key'], 'call_sounds' => ['ref'], 'woo_orders' => ['once_key'], 'woo_shops' => ['word_hash', 'back_hash', 'keys', 'door', 'door_hash', 'door_secret'], 'ad_events' => ['visit'], 'courier_accounts' => ['keys', 'door', 'door_hash', 'door_secret'], 'inbox_lines' => ['secret'],
        'orders' => ['token', 'once_key'], 'pay_accounts' => ['keys'], 'pay_tries' => ['link', 'once_key'], 'pay_claims' => ['once_key'], 'pay_phones' => ['key_hash'], 'pay_phone_codes' => ['code_hash'], 'spend_accounts' => ['secret'], 'exports' => ['name'],
    ];

    private const AT_ONCE = 1000;

    /** @return list<string> */
    public static function tables(): array
    {
        return array_values(array_map(fn (stdClass $row) => (string) $row->name, DB::select(<<<'SQL'
            select c.relname as name from pg_class c join pg_attribute a on a.attrelid = c.oid and a.attname = 'shop_id' and not a.attisdropped
             where c.relnamespace = 'public'::regnamespace and c.relkind in ('r', 'p') order by 1
        SQL)));
    }

    /** @return list<string> */
    public static function columns(string $table): array
    {
        $all = array_map(fn (stdClass $row) => (string) $row->name, DB::select(
            'select attname as name from pg_attribute where attrelid = ?::regclass and attnum > 0 and not attisdropped order by attnum', ["public.$table"],
        ));

        return array_values(array_diff($all, ['shop_id'], self::SECRET[$table] ?? []));
    }

    /**
     * Rows come in small parts, so a big shop does not fill the memory. Needs a transaction.
     *
     * @return Generator<int, list<string|null>>
     */
    public static function rows(string $question): Generator
    {
        DB::statement("declare everything no scroll cursor for $question");
        try {
            while (($some = DB::select('fetch '.self::AT_ONCE.' from everything')) !== []) {
                foreach ($some as $row) {
                    yield array_map(fn (mixed $cell) => match (true) {
                        $cell === null => null,
                        is_bool($cell) => $cell ? 'yes' : 'no',
                        is_scalar($cell) => (string) $cell,
                        default => null,
                    }, array_values((array) $row));
                }
            }
        } finally {
            DB::statement('close everything');
        }
    }

    public static function question(string $table): string
    {
        $columns = implode(', ', array_map(fn (string $name) => "\"$name\"", self::columns($table)));

        return "select $columns from public.\"$table\" where shop_id = public.current_shop()";
    }

    /** The three that a person opens first, with names instead of numbers and taka instead of poisha. */
    public const READABLE = [
        'orders' => <<<'SQL'
            select o.number, to_char(o.created_at, 'YYYY-MM-DD HH12:MI AM'), o.state, o.name, o.phone, o.phone2, o.address, o.area,
                   (select string_agg(l.quantity || ' x ' || l.name || coalesce(' (' || nullif(l.label, '') || ')', ''), '; ' order by l.id) from public.order_lines l where l.order_id = o.id and l.shop_id = o.shop_id),
                   round(o.subtotal / 100.0, 2), round((o.discount + o.lowered) / 100.0, 2), round(o.delivery / 100.0, 2), round(o.total / 100.0, 2), round(o.paid / 100.0, 2),
                   (select string_agg(p.courier || ' ' || coalesce(p.code, ''), '; ' order by p.id) from public.parcels p where p.order_id = o.id and p.shop_id = o.shop_id), o.note
              from public.orders o where o.shop_id = public.current_shop() order by o.id
            SQL,
        'products' => <<<'SQL'
            select p.name, v.option1, v.option2, c.name, p.status, v.sku, v.barcode, round(v.price / 100.0, 2), round(v.offer_price / 100.0, 2), s.on_hand, s.held, round(s.unit_cost / 100.0, 2), p.description
              from public.products p join public.variants v on v.product_id = p.id and v.shop_id = p.shop_id
              left join public.categories c on c.id = p.category_id and c.shop_id = p.shop_id left join public.stock_levels s on s.variant_id = v.id and s.shop_id = v.shop_id
             where p.shop_id = public.current_shop() order by p.id, v.position, v.id
            SQL,
        'customers' => <<<'SQL'
            select c.name, c.phone, count(o.id), round(coalesce(sum(o.total) filter (where o.state = 'delivered'), 0) / 100.0, 2), to_char(max(o.created_at), 'YYYY-MM-DD')
              from public.customers c left join public.orders o on o.customer_id = c.id and o.shop_id = c.shop_id and o.binned_at is null
             where c.shop_id = public.current_shop() group by c.id order by c.id
            SQL,
    ];

    /** Two sums without a name would have the same one, and the second would take the place of the first. */
    public static function numbered(string $question, int $columns): string
    {
        return "select * from ($question) as readable (".implode(', ', array_map(fn (int $at) => "c$at", range(1, $columns))).')';
    }

    public const STATES = ['orders' => [2, 'ui.order.tabs'], 'products' => [4, 'ui.state']];

    /** Excel runs a cell that begins like a sum, also behind signs that nobody sees. A buyer can write one into a name. */
    public static function harmless(?string $cell): string
    {
        $cell = (string) $cell;

        return preg_match('/^(?:[\p{Z}\p{C}]*[=+\-@＝＋－＠]|\s*[\t\r])/u', $cell) !== 0 && preg_match('/^[+-]?\d+(\.\d+)?$/D', $cell) !== 1 ? "'$cell" : $cell;
    }
}
