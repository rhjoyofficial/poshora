<?php

use App\Support\OlderVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('product_id');
            $table->smallInteger('stars');
            $table->string('name', 40);
            $table->string('words', 600)->nullable();
            $table->jsonb('photos')->default('[]');
            // held: it promises something that needs a proof, so somebody of the shop looks first.
            $table->string('state', 10)->default('shown');
            $table->string('reason', 12)->nullable();
            $table->string('answer', 400)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('answered_at')->nullable();
            $table->foreign(['shop_id', 'order_id'])->references(['shop_id', 'id'])->on('orders')->cascadeOnDelete();
            $table->foreign(['shop_id', 'product_id'])->references(['shop_id', 'id'])->on('products')->cascadeOnDelete();
            $table->unique(['order_id', 'product_id']);
            $table->index(['shop_id', 'product_id', 'id']);
            $table->index(['shop_id', 'id']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE reviews ADD CONSTRAINT reviews_stars CHECK (stars BETWEEN 1 AND 5);
            ALTER TABLE reviews ADD CONSTRAINT reviews_state CHECK (state IN ('shown','held','hidden') AND (state = 'hidden') = (reason IS NOT NULL)
                AND reason IN ('insult','private','other','advert'));
            ALTER TABLE reviews ADD CONSTRAINT reviews_photos CHECK (jsonb_typeof(photos) = 'array' AND jsonb_array_length(photos) <= 3);

            -- No review without a parcel that arrived, and only for something of it that stayed. Not even the shop itself can write one.
            CREATE OR REPLACE FUNCTION add_review() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF NEW.shop_id IS DISTINCT FROM public.current_shop() OR NOT EXISTS (SELECT 1 FROM public.orders o WHERE o.id = NEW.order_id AND o.shop_id = NEW.shop_id AND o.state = 'delivered' FOR SHARE)
                        OR NOT EXISTS (SELECT 1 FROM public.pieces_kept(NEW.order_id) k JOIN public.variants v ON v.id::text = k.id WHERE v.product_id = NEW.product_id AND k.kept > 0) THEN
                        RAISE EXCEPTION 'Only for what was bought and stayed' USING ERRCODE = 'PS006';
                    END IF;
                    IF NEW.state = 'hidden' THEN
                        RAISE EXCEPTION 'A new review is not hidden' USING ERRCODE = 'PS006';
                    END IF;
                    NEW.answer := NULL; NEW.answered_at := NULL; NEW.created_at := clock_timestamp();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER add BEFORE INSERT ON reviews FOR EACH ROW EXECUTE FUNCTION add_review();
            CREATE OR REPLACE FUNCTION treat_review() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF NEW.state = 'held' AND OLD.state <> 'held' THEN
                        RAISE EXCEPTION 'It is shown or hidden' USING ERRCODE = 'PS006';
                    END IF;
                    IF NEW.answer IS DISTINCT FROM OLD.answer THEN
                        NEW.answered_at := CASE WHEN NEW.answer IS NULL THEN NULL ELSE clock_timestamp() END;
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER treat BEFORE UPDATE ON reviews FOR EACH ROW EXECUTE FUNCTION treat_review();
            REVOKE ALL ON FUNCTION add_review(), treat_review() FROM PUBLIC;

            ALTER TABLE reviews ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON reviews USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            -- Stars, words, name and photos are the buyer's. Nobody changes them afterwards.
            GRANT SELECT, INSERT, UPDATE (state, reason, answer) ON reviews TO poshora_app;
            GRANT USAGE ON SEQUENCE reviews_id_seq TO poshora_app;

            ALTER TABLE shops DROP CONSTRAINT shops_menus;
            ALTER TABLE shops ADD CONSTRAINT shops_menus CHECK (jsonb_typeof(menus_off) = 'array'
                AND menus_off <@ '["products","stock","reviews","customers","couriers","returns","payouts","purchases","accounts","offers","look","staff"]'::jsonb);
        SQL);
    }

    public function down(): void
    {
        OlderVersion::refuseIfUsed(['reviews']);

        Schema::dropIfExists('reviews');
        DB::unprepared(<<<'SQL'
            DROP FUNCTION add_review(), treat_review();
            UPDATE shops SET menus_off = menus_off - 'reviews' WHERE menus_off @> '["reviews"]';
            ALTER TABLE shops DROP CONSTRAINT shops_menus;
            ALTER TABLE shops ADD CONSTRAINT shops_menus CHECK (jsonb_typeof(menus_off) = 'array'
                AND menus_off <@ '["products","stock","customers","couriers","returns","payouts","purchases","accounts","offers","look","staff"]'::jsonb);
        SQL);
    }
};
