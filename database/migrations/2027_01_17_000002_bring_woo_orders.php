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
            // How far their changes have been read, by their own clock.
            $table->timestampTz('read_until')->nullable();
            // Where a reading stands that did not fit into one turn.
            $table->jsonb('read_mark')->nullable();
            $table->timestampTz('next_at')->nullable();
            $table->smallInteger('fails')->default(0);
        });

        // What is sold there, and which of our sizes that is.
        Schema::create('woo_goods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('address', 300);
            $table->unsignedBigInteger('product');
            $table->unsignedBigInteger('kind')->default(0);
            $table->string('name', 200);
            $table->string('sku', 100)->nullable();
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->boolean('by_hand')->default(false);
            $table->timestampsTz();
            $table->unique(['shop_id', 'address', 'product', 'kind']);
            $table->index(['shop_id', 'variant_id']);
        });

        // Every order from there that we took or could not take. It stays when the joining ends, so none
        // comes a second time. Nothing about the buyer stands here.
        Schema::create('woo_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('address', 300);
            $table->unsignedBigInteger('number');
            $table->string('shown', 40);
            $table->string('there', 30);
            $table->boolean('paid')->default(false);
            $table->bigInteger('total')->nullable();
            $table->string('state', 5)->default('waits');
            $table->string('why', 6)->nullable();
            // Rows of woo_goods that we do not know.
            $table->jsonb('missing')->default('[]');
            $table->unsignedBigInteger('order_id')->nullable()->unique();
            // For our order. By chance, because whoever knows the key of an order can open it in the checkout.
            $table->uuid('once_key')->default(DB::raw('gen_random_uuid()'));
            $table->timestampTz('tried_at')->useCurrent();
            $table->timestampsTz();
            $table->unique(['shop_id', 'address', 'number']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE woo_goods ADD CONSTRAINT woo_goods_variant FOREIGN KEY (shop_id, variant_id) REFERENCES variants (shop_id, id) ON DELETE SET NULL (variant_id);
            ALTER TABLE woo_orders ADD CONSTRAINT woo_orders_order FOREIGN KEY (shop_id, order_id) REFERENCES orders (shop_id, id) ON DELETE SET NULL (order_id);
            ALTER TABLE woo_orders ADD CONSTRAINT woo_orders_state CHECK (state IN ('waits','made','left') AND (state = 'waits') = (why IS NOT NULL) AND (order_id IS NULL OR state = 'made'));
            ALTER TABLE woo_orders ADD CONSTRAINT woo_orders_why CHECK (why IN ('goods','buyer','money','big','plan','state','fault','silent'));
            CREATE INDEX woo_orders_waits ON woo_orders (shop_id, tried_at) WHERE state = 'waits';
            CREATE INDEX woo_shops_next ON woo_shops (next_at) WHERE state = 'on';
            ALTER TABLE orders DROP CONSTRAINT orders_source;
            ALTER TABLE orders ADD CONSTRAINT orders_source CHECK (source IN ('shop','landing','hand','message','woo'));

            ALTER TABLE woo_goods ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON woo_goods USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            ALTER TABLE woo_orders ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON woo_orders USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            GRANT SELECT, INSERT ON woo_goods, woo_orders TO poshora_app;
            GRANT UPDATE (name, sku, variant_id, by_hand, updated_at) ON woo_goods TO poshora_app;
            GRANT UPDATE (there, paid, total, state, why, missing, order_id, tried_at, updated_at) ON woo_orders TO poshora_app;
            GRANT USAGE ON SEQUENCE woo_goods_id_seq, woo_orders_id_seq TO poshora_app;

            -- Hands out the shops whose turn it is, each to one worker only.
            CREATE OR REPLACE FUNCTION woo_due(most integer) RETURNS TABLE (shop_id bigint, id bigint)
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ UPDATE public.woo_shops w SET next_at = now() + interval '10 minutes'
                       WHERE w.id IN (SELECT x.id FROM public.woo_shops x JOIN public.shops s ON s.id = x.shop_id WHERE x.state = 'on' AND x.next_at <= now() AND s.status <> 'closed'
                                      ORDER BY x.next_at LIMIT most FOR UPDATE OF x SKIP LOCKED) RETURNING w.shop_id, w.id $$;
            REVOKE ALL ON FUNCTION woo_due(integer) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION woo_due(integer) TO poshora_app;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('woo_shops')->exists() || DB::table('woo_orders')->exists() || DB::table('woo_goods')->exists() || DB::table('orders')->where('source', 'woo')->exists()) {
            throw new RuntimeException('There are orders from WooCommerce shops, which the older version does not know.');
        }
        DB::unprepared(<<<'SQL'
            DROP FUNCTION woo_due(integer);
            ALTER TABLE orders DROP CONSTRAINT orders_source;
            ALTER TABLE orders ADD CONSTRAINT orders_source CHECK (source IN ('shop','landing','hand','message'));
            DROP TABLE woo_orders, woo_goods;
            DROP INDEX woo_shops_next;
            ALTER TABLE woo_shops DROP COLUMN read_until, DROP COLUMN read_mark, DROP COLUMN next_at, DROP COLUMN fails;
            SQL);
    }
};
