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
        Schema::create('return_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('variant_id');
            // Every piece that was sold has one of these answers.
            $table->integer('good');
            $table->integer('damaged');
            $table->integer('missing');
            $table->integer('wrong');
            $table->string('note', 200)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('by_name', 80)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign(['shop_id', 'order_id'])->references(['shop_id', 'id'])->on('orders')->cascadeOnDelete();
            $table->foreign(['shop_id', 'variant_id'])->references(['shop_id', 'id'])->on('variants')->restrictOnDelete();
            $table->unique(['order_id', 'variant_id']);
            $table->index('shop_id');
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE return_checks ADD CONSTRAINT return_checks_pieces CHECK (good >= 0 AND damaged >= 0 AND missing >= 0 AND wrong >= 0 AND good + damaged + missing + wrong > 0);

            -- Goods that come back are worth what they were worth when they left.
            ALTER TABLE stock_moves DROP CONSTRAINT moves_total;
            ALTER TABLE stock_moves ADD CONSTRAINT moves_total CHECK (total_cost IS NULL OR (kind IN ('bought','sent_back') AND total_cost BETWEEN 0 AND 100000000000000)
                OR (kind = 'returned' AND change > 0 AND total_cost BETWEEN 0 AND 100000000000000));

            CREATE OR REPLACE FUNCTION add_return_check() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE o public.orders; sold bigint;
                BEGIN
                    SELECT * INTO o FROM public.orders x WHERE x.id = NEW.order_id AND x.shop_id = NEW.shop_id AND x.shop_id = public.current_shop() FOR UPDATE;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'No such order in this shop' USING ERRCODE = 'PS404';
                    END IF;
                    IF o.state <> 'returned' THEN
                        RAISE EXCEPTION 'Only what came back can be looked at' USING ERRCODE = 'PS006';
                    END IF;
                    SELECT sum(l.quantity) INTO sold FROM public.order_lines l WHERE l.order_id = NEW.order_id AND l.variant_id = NEW.variant_id;
                    IF sold IS DISTINCT FROM (NEW.good + NEW.damaged + NEW.missing + NEW.wrong)::bigint THEN
                        RAISE EXCEPTION 'Every piece needs one answer' USING ERRCODE = 'PS009';
                    END IF;
                    NEW.user_id := public.current_person();
                    NEW.created_at := clock_timestamp();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER add BEFORE INSERT ON return_checks FOR EACH ROW EXECUTE FUNCTION add_return_check();

            -- The goods are in the book again, so "it did not come back after all" is over.
            CREATE OR REPLACE FUNCTION checked_return_stays() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF EXISTS (SELECT 1 FROM public.return_checks r WHERE r.order_id = OLD.id) THEN
                        RAISE EXCEPTION 'What came back was already looked at' USING ERRCODE = 'PS010';
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER checked_stays BEFORE UPDATE ON orders FOR EACH ROW
                WHEN (OLD.state = 'returned' AND NEW.state <> 'returned') EXECUTE FUNCTION checked_return_stays();

            REVOKE ALL ON FUNCTION add_return_check(), checked_return_stays() FROM PUBLIC;
            ALTER TABLE return_checks ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON return_checks USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            GRANT SELECT, INSERT ON return_checks TO poshora_app;
            GRANT USAGE ON SEQUENCE return_checks_id_seq TO poshora_app;
        SQL);
    }

    public function down(): void
    {
        OlderVersion::refuseIfUsed(OlderVersion::PAYOUTS);

        DB::unprepared(<<<'SQL'
            DROP TRIGGER checked_stays ON orders;
            DROP TABLE return_checks;
            DROP FUNCTION add_return_check(), checked_return_stays();
            ALTER TABLE stock_moves DROP CONSTRAINT moves_total;
            ALTER TABLE stock_moves ADD CONSTRAINT moves_total CHECK (total_cost IS NULL OR (kind IN ('bought','sent_back') AND total_cost BETWEEN 0 AND 100000000000000));
        SQL);
    }
};
