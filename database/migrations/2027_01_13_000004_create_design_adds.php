<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A new product or category that somebody asked for in the chat. It is only a card until there is a yes. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('design_adds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('turn_id');
            $table->string('kind', 8);
            $table->string('name', 120);
            $table->text('text')->nullable();
            $table->string('category', 60)->nullable();
            $table->bigInteger('price')->nullable();
            $table->bigInteger('offer_price')->nullable();
            $table->integer('pieces')->nullable();
            // The photo itself stands on the turn.
            $table->boolean('with_photo')->default(false);
            $table->string('state', 5)->default('open');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('ended_at')->nullable();
            $table->foreign(['shop_id', 'turn_id'])->references(['shop_id', 'id'])->on('design_turns')->cascadeOnDelete();
            $table->index('turn_id');
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE design_adds ADD CONSTRAINT adds_kind CHECK (CASE kind
                WHEN 'product' THEN price BETWEEN 1 AND 100000000000 AND coalesce(offer_price BETWEEN 1 AND price - 1, true) AND coalesce(pieces BETWEEN 0 AND 1000000, true)
                WHEN 'category' THEN num_nonnulls(text, category, price, offer_price, pieces, product_id) = 0 AND NOT with_photo
                ELSE false END);
            ALTER TABLE design_adds ADD CONSTRAINT adds_state CHECK (state IN ('open','done','left') AND (state = 'open') = (ended_at IS NULL));
            ALTER TABLE design_adds ADD CONSTRAINT adds_product_of_shop FOREIGN KEY (shop_id, product_id) REFERENCES products (shop_id, id) ON DELETE SET NULL (product_id);
            CREATE INDEX adds_open ON design_adds (created_at) WHERE state = 'open';
            CREATE TRIGGER finish BEFORE UPDATE OF state ON design_adds FOR EACH ROW EXECUTE FUNCTION end_offer();

            -- Cards that nobody answered. Gives the photos that nothing needs any more.
            CREATE OR REPLACE FUNCTION forget_adds(most integer) RETURNS SETOF text
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ WITH old AS (
                        UPDATE public.design_adds a SET state = 'left' WHERE a.id IN (
                            SELECT o.id FROM public.design_adds o WHERE o.state = 'open' AND o.created_at < now() - interval '1 day' ORDER BY o.id LIMIT most FOR UPDATE SKIP LOCKED)
                        RETURNING a.turn_id, a.with_photo)
                      SELECT DISTINCT t.photo ->> 'path' FROM old JOIN public.design_turns t ON t.id = old.turn_id
                       WHERE old.with_photo AND t.photo IS NOT NULL AND strpos(coalesce(t.draft::text, ''), t.photo ->> 'path') = 0 $$;

            REVOKE ALL ON FUNCTION forget_adds(integer) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION forget_adds(integer) TO poshora_app;
            GRANT SELECT, INSERT ON design_adds TO poshora_app;
            GRANT UPDATE (state, product_id) ON design_adds TO poshora_app;
            GRANT USAGE ON SEQUENCE design_adds_id_seq TO poshora_app;
            ALTER TABLE design_adds ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON design_adds USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION forget_adds(integer); DROP TABLE design_adds;');
    }
};
