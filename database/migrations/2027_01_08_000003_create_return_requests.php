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
        Schema::table('shop_fronts', function (Blueprint $table) {
            // How long after delivery a buyer may ask from the order page. Zero: not at all.
            $table->smallInteger('return_days')->default(7);
        });

        Schema::create('return_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->string('kind', 10);
            $table->string('reason', 20);
            $table->string('words', 300)->nullable();
            // How many of which size: {"12": 1}.
            $table->jsonb('pieces');
            $table->string('state', 10)->default('open');
            $table->string('answer', 300)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('by_name', 80)->nullable();
            $table->timestampTz('answered_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign(['shop_id', 'order_id'])->references(['shop_id', 'id'])->on('orders')->cascadeOnDelete();
            $table->unique(['shop_id', 'order_id', 'id']);
        });

        // Of a buyer, with the request; or of who opened the parcel, without one.
        Schema::create('return_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('request_id')->nullable();
            $table->string('name', 40)->unique();
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign(['shop_id', 'order_id'])->references(['shop_id', 'id'])->on('orders')->cascadeOnDelete();
            $table->foreign(['shop_id', 'order_id', 'request_id'])->references(['shop_id', 'order_id', 'id'])->on('return_requests')->cascadeOnDelete();
            $table->index(['shop_id', 'order_id']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE shop_fronts ADD CONSTRAINT shop_fronts_return_days CHECK (return_days BETWEEN 0 AND 60);
            ALTER TABLE return_requests ADD CONSTRAINT return_requests_kind CHECK (kind IN ('return','exchange'));
            ALTER TABLE return_requests ADD CONSTRAINT return_requests_reason CHECK (reason IN ('damaged','wrong','fit','not_as_shown','other'));
            ALTER TABLE return_requests ADD CONSTRAINT return_requests_state CHECK (state IN ('open','yes','no') AND (state = 'open') = (answered_at IS NULL));
            ALTER TABLE return_requests ADD CONSTRAINT return_requests_no_needs_words CHECK (state <> 'no' OR answer IS NOT NULL);
            CREATE UNIQUE INDEX return_requests_one_open ON return_requests (order_id) WHERE state = 'open';
            CREATE INDEX return_requests_waiting ON return_requests (shop_id, created_at) WHERE state = 'open';

            CREATE OR REPLACE FUNCTION add_return_request() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE o public.orders;
                BEGIN
                    SELECT * INTO o FROM public.orders x WHERE x.id = NEW.order_id AND x.shop_id = NEW.shop_id AND x.shop_id = public.current_shop() FOR UPDATE;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'No such order in this shop' USING ERRCODE = 'PS404';
                    END IF;
                    IF o.state <> 'delivered' OR (SELECT count(*) FROM public.return_requests r WHERE r.order_id = NEW.order_id) >= 3 THEN
                        RAISE EXCEPTION 'This order takes no request' USING ERRCODE = 'PS006';
                    END IF;
                    IF jsonb_typeof(NEW.pieces) <> 'object' OR NEW.pieces = '{}'::jsonb OR EXISTS (
                        SELECT 1 FROM jsonb_each(NEW.pieces) p
                        LEFT JOIN (SELECT l.variant_id::text AS id, sum(l.quantity) AS sold FROM public.order_lines l WHERE l.order_id = NEW.order_id GROUP BY 1) s ON s.id = p.key
                        WHERE s.id IS NULL OR CASE WHEN jsonb_typeof(p.value) = 'number' THEN (p.value)::numeric < 1 OR (p.value)::numeric > s.sold OR (p.value)::numeric % 1 <> 0 ELSE true END
                    ) THEN
                        RAISE EXCEPTION 'These are not pieces of this order' USING ERRCODE = 'PS009';
                    END IF;
                    NEW.state := 'open'; NEW.answer := NULL; NEW.user_id := NULL; NEW.by_name := NULL; NEW.answered_at := NULL;
                    NEW.created_at := clock_timestamp();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER add BEFORE INSERT ON return_requests FOR EACH ROW EXECUTE FUNCTION add_return_request();

            -- One answer, and it stays: the buyer has read it.
            CREATE OR REPLACE FUNCTION answer_return_request() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF OLD.state <> 'open' OR NEW.state = 'open' THEN
                        RAISE EXCEPTION 'A request is answered once' USING ERRCODE = 'PS006';
                    END IF;
                    NEW.user_id := public.current_person();
                    NEW.answered_at := clock_timestamp();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER answer BEFORE UPDATE ON return_requests FOR EACH ROW EXECUTE FUNCTION answer_return_request();

            CREATE OR REPLACE FUNCTION add_return_photo() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    PERFORM 1 FROM public.orders x WHERE x.id = NEW.order_id AND x.shop_id = NEW.shop_id AND x.shop_id = public.current_shop() FOR UPDATE;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'No such order in this shop' USING ERRCODE = 'PS404';
                    END IF;
                    IF (SELECT count(*) FROM public.return_photos p WHERE p.order_id = NEW.order_id AND p.request_id IS NOT DISTINCT FROM NEW.request_id) >= 3 THEN
                        RAISE EXCEPTION 'Three photos are enough' USING ERRCODE = 'PS009';
                    END IF;
                    NEW.created_at := clock_timestamp();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER add BEFORE INSERT ON return_photos FOR EACH ROW EXECUTE FUNCTION add_return_photo();

            REVOKE ALL ON FUNCTION add_return_request(), answer_return_request(), add_return_photo() FROM PUBLIC;
            ALTER TABLE return_requests ENABLE ROW LEVEL SECURITY;
            ALTER TABLE return_photos ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON return_requests USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            CREATE POLICY own_shop ON return_photos USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            GRANT SELECT, INSERT ON return_requests, return_photos TO poshora_app;
            GRANT UPDATE (state, answer, by_name) ON return_requests TO poshora_app;
            GRANT USAGE ON SEQUENCE return_requests_id_seq, return_photos_id_seq TO poshora_app;
        SQL);
    }

    public function down(): void
    {
        OlderVersion::refuseIfUsed(OlderVersion::PAYOUTS);

        DB::unprepared(<<<'SQL'
            DROP TABLE return_photos;
            DROP TABLE return_requests;
            DROP FUNCTION add_return_request(), answer_return_request(), add_return_photo();
            ALTER TABLE shop_fronts DROP COLUMN return_days;
        SQL);
    }
};
