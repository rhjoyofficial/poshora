<?php

use App\Support\ChangeFunction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Anybody can order in the WooCommerce shop of a seller too. So those take their place with the yes as well. */
    private const BEFORE = "('shop', 'landing')";

    private const AFTER = "('shop', 'landing', 'woo')";

    public function up(): void
    {
        $this->change(self::BEFORE, self::AFTER);
        // Nearly every order has that moment now, so the count is read from here alone.
        DB::unprepared('DROP INDEX orders_opened_again; CREATE INDEX orders_opened_again ON orders (shop_id, counts_from) INCLUDE (created_at, state, binned_at, source, id) WHERE counts_from IS NOT NULL;');
    }

    public function down(): void
    {
        $this->change(self::AFTER, self::BEFORE);
        DB::unprepared('DROP INDEX orders_opened_again; CREATE INDEX orders_opened_again ON orders (shop_id, counts_from) WHERE counts_from IS NOT NULL;');
    }

    /**
     * @param  literal-string  $from
     * @param  literal-string  $to
     */
    private function change(string $from, string $to): void
    {
        ChangeFunction::texts('shops_to_warn()', [["o.source NOT IN $from", "o.source NOT IN $to"]]);
        // It stands there twice: for orders of this month, and for older ones that count now.
        $counts = fn (string $sources): array => array_map(
            fn (string $when): string => "(o.state <> 'new' OR o.source NOT IN $sources)$when", [' AND o.created_at >= m.start', ' AND o.counts_from >= m.start'],
        );
        ChangeFunction::texts('plan_use(timestamptz)', array_map(null, $counts($from), $counts($to)));

        $yes = "OLD.state = 'new' AND NEW.state NOT IN ('new', 'cancelled') AND NEW.source IN $to";
        DB::unprepared("
            DROP TRIGGER crossing_again ON orders;
            DROP TRIGGER counts_from_yes ON orders;
            CREATE TRIGGER counts_from_yes BEFORE UPDATE ON orders FOR EACH ROW WHEN ($yes) EXECUTE FUNCTION count_order_from_yes();
            CREATE TRIGGER crossing_again AFTER UPDATE ON orders FOR EACH ROW WHEN ($yes AND OLD.counts_from IS NOT NULL) EXECUTE FUNCTION note_crossing();
        ");
    }
};
