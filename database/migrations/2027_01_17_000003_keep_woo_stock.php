<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('woo_shops', function (Blueprint $table) {
            // Off until the seller has seen both numbers and says yes: with nothing counted here, a full shop there would be empty at once.
            $table->boolean('stock_on')->default(false);
            // One reader at a time, or an older number could be sent after a newer one.
            $table->timestampTz('busy_until')->nullable();
            // When their list of goods was last read.
            $table->timestampTz('goods_at')->nullable();
            // When all of it had been read.
            $table->timestampTz('listed_at')->nullable();
            // The last time that their shop gave all the answers.
            $table->timestampTz('answered_at')->nullable();
        });
        Schema::table('woo_goods', function (Blueprint $table) {
            // Their number when we last saw it.
            $table->integer('there')->nullable();
            // The number that they have from us. Empty when something happened there that can have changed it.
            $table->integer('sent')->nullable();
            $table->timestampTz('sent_at')->nullable();
            $table->boolean('trouble')->default(false);
        });
        Schema::table('woo_orders', function (Blueprint $table) {
            // Our sizes in an order that waits, with the pieces. They are sold there, so they are not free here.
            $table->jsonb('goods')->default('{}');
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE woo_orders ADD CONSTRAINT woo_orders_goods CHECK (jsonb_typeof(goods) = 'object');
            GRANT UPDATE (goods) ON woo_orders TO poshora_app;
            GRANT UPDATE (there, sent, sent_at, trouble) ON woo_goods TO poshora_app;
            CREATE INDEX orders_woo_new ON orders (shop_id) WHERE source = 'woo' AND state = 'new';

            -- After a change here their shop is next. At the very end of the work, when all shelves
            -- are locked already, so two people who pack at the same time never wait for each other.
            CREATE OR REPLACE FUNCTION woo_shelf_moved() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    UPDATE public.woo_shops w SET next_at = date_trunc('second', now())
                     WHERE w.shop_id = NEW.shop_id AND w.stock_on AND w.state = 'on' AND w.next_at > now()
                       AND EXISTS (SELECT 1 FROM public.woo_goods g WHERE g.shop_id = NEW.shop_id AND g.variant_id = NEW.variant_id);
                    RETURN NULL;
                END $$;
            CREATE CONSTRAINT TRIGGER woo_moved AFTER UPDATE ON stock_levels DEFERRABLE INITIALLY DEFERRED FOR EACH ROW
                WHEN ((OLD.on_hand, OLD.held, OLD.counted) IS DISTINCT FROM (NEW.on_hand, NEW.held, NEW.counted)) EXECUTE FUNCTION woo_shelf_moved();

            CREATE OR REPLACE FUNCTION woo_order_moved() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    UPDATE public.woo_shops w SET next_at = date_trunc('second', now()) WHERE w.shop_id = NEW.shop_id AND w.stock_on AND w.state = 'on' AND w.next_at > now();
                    RETURN NULL;
                END $$;
            CREATE CONSTRAINT TRIGGER woo_moved AFTER UPDATE ON orders DEFERRABLE INITIALLY DEFERRED FOR EACH ROW
                WHEN (NEW.source = 'woo' AND OLD.state IS DISTINCT FROM NEW.state) EXECUTE FUNCTION woo_order_moved();
            REVOKE ALL ON FUNCTION woo_shelf_moved(), woo_order_moved() FROM PUBLIC;
            SQL);
    }

    public function down(): void
    {
        // Before anything is taken away that a joined shop needs.
        if (DB::table('woo_shops')->exists()) {
            throw new RuntimeException('Shops are joined to a WooCommerce shop, which the older version does not know. Set WOO_DRIVER=off and leave the tables.');
        }
        DB::unprepared(<<<'SQL'
            DROP TRIGGER woo_moved ON stock_levels;
            DROP TRIGGER woo_moved ON orders;
            DROP FUNCTION woo_shelf_moved(), woo_order_moved();
            DROP INDEX orders_woo_new;
            ALTER TABLE woo_orders DROP COLUMN goods;
            ALTER TABLE woo_goods DROP COLUMN there, DROP COLUMN sent, DROP COLUMN sent_at, DROP COLUMN trouble;
            ALTER TABLE woo_shops DROP COLUMN stock_on, DROP COLUMN busy_until, DROP COLUMN goods_at, DROP COLUMN listed_at, DROP COLUMN answered_at;
            SQL);
    }
};
