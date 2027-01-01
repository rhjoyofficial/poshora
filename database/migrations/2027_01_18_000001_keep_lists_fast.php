<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A list of a shop shows its newest rows first. Knowing that the rows lie in the order of their numbers, the
     * database finds the way down the numbers of all shops about as cheap as the index of the one shop. On some
     * days it takes that way, and a shop whose orders are older than those of others waits five seconds.
     * Without that knowledge it always goes by the index of the shop. The number itself is unique anyway.
     */
    public function up(): void
    {
        foreach (self::tables() as $table) {
            DB::statement("ALTER TABLE \"$table\" ALTER COLUMN id SET STATISTICS 0");
            DB::select("SELECT pg_clear_attribute_stats('public', ?, 'id', false)", [$table]);
        }
    }

    public function down(): void
    {
        foreach (self::tables() as $table) {
            DB::statement("ALTER TABLE \"$table\" ALTER COLUMN id SET STATISTICS DEFAULT");
            DB::statement("ANALYZE \"$table\" (id)");
        }
    }

    /** @return list<string> */
    private static function tables(): array
    {
        return array_column(DB::select("
            SELECT c.relname AS name FROM pg_class c JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'id' AND NOT a.attisdropped
            WHERE c.relnamespace = 'public'::regnamespace AND c.relkind = 'r'
              AND EXISTS (SELECT 1 FROM pg_attribute s WHERE s.attrelid = c.oid AND s.attname = 'shop_id' AND NOT s.attisdropped)
            ORDER BY 1"), 'name');
    }
};
