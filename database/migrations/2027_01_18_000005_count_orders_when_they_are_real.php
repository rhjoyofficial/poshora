<?php

use App\Support\ChangeFunction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Anybody can send an order on the page of a shop. If each took a place in the plan, a stranger with invented
     * numbers could close a shop. So such an order takes its place when the seller says yes to it, and from then on.
     */
    private const REAL = "(o.state <> 'new' OR o.source NOT IN ('shop', 'landing'))";

    private const YES = "OLD.state = 'new' AND NEW.state NOT IN ('new', 'cancelled') AND NEW.source IN ('shop', 'landing')";

    /** @return array<string, list<array{string, string}>> */
    private static function changes(): array
    {
        $and = fn (string $before, string $after): array => [$before.$after, "$before AND ".self::REAL.$after];

        return [
            'plan_use(timestamptz)' => [
                $and('o.binned_at IS NULL', ' AND o.created_at >= m.start UNION ALL'),
                $and('o.binned_at IS NULL', ' AND o.counts_from >= m.start AND o.created_at < m.start'),
            ],
            'shops_to_warn()' => [$and("o.state <> 'cancelled' AND o.binned_at IS NULL", "\n")],
        ];
    }

    public function up(): void
    {
        foreach (self::changes() as $function => $changes) {
            ChangeFunction::texts($function, $changes);
        }
        DB::unprepared("
            -- With the source in it, the count is still read from here alone.
            DROP INDEX orders_of_month;
            CREATE INDEX orders_of_month ON orders (shop_id, created_at, id) INCLUDE (state, binned_at, counts_from, source);

            -- Taking the yes back and giving it again in the same month moves nothing.
            CREATE OR REPLACE FUNCTION count_order_from_yes() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
                AS \$\$ BEGIN
                    IF NEW.counts_from IS NULL OR NEW.counts_from < date_trunc('month', clock_timestamp() AT TIME ZONE 'Asia/Dhaka') AT TIME ZONE 'Asia/Dhaka' THEN
                        NEW.counts_from := clock_timestamp();
                    END IF;
                    RETURN NEW;
                END \$\$;
            REVOKE ALL ON FUNCTION count_order_from_yes() FROM PUBLIC;
            CREATE TRIGGER counts_from_yes BEFORE UPDATE ON orders FOR EACH ROW WHEN (".self::YES.') EXECUTE FUNCTION count_order_from_yes();
            -- One that counted before, or was opened again. Its week must not begin anew.
            CREATE TRIGGER crossing_again AFTER UPDATE ON orders FOR EACH ROW WHEN ('.self::YES.' AND OLD.counts_from IS NOT NULL) EXECUTE FUNCTION note_crossing();
        ');
    }

    public function down(): void
    {
        DB::unprepared('
            DROP TRIGGER crossing_again ON orders;
            DROP TRIGGER counts_from_yes ON orders;
            DROP FUNCTION count_order_from_yes();
            DROP INDEX orders_of_month;
            CREATE INDEX orders_of_month ON orders (shop_id, created_at, id) INCLUDE (state, binned_at, counts_from);
        ');
        foreach (self::changes() as $function => $changes) {
            ChangeFunction::texts($function, array_map(array_reverse(...), $changes));
        }
    }
};
