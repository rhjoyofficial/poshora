<?php

use App\Support\OlderVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['payouts', 'payout_lines', 'payout_columns', 'payout_accepts'];

    public function up(): void
    {
        DB::unprepared('CREATE UNIQUE INDEX parcels_own ON parcels (shop_id, id); CREATE INDEX parcels_courier ON parcels (shop_id, courier);');

        Schema::create('payouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('courier', 40);
            $table->string('reference', 60);
            $table->date('day');
            // What really reached the bank or the hand.
            $table->bigInteger('received');
            $table->string('state', 8)->default('open');
            $table->string('file_name', 120);
            $table->char('file_hash', 64);
            // The lines as they came, until somebody has agreed. Then they stand in payout_lines.
            $table->jsonb('sheet')->nullable();
            $table->boolean('cut')->default(false);
            $table->timestampTz('closed_at')->nullable();
            $table->timestampTz('turned_at')->nullable();
            $table->string('turned_why', 200)->nullable();
            $table->string('turned_by', 80)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('by_name', 80)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['shop_id', 'id']);
            $table->index(['shop_id', 'day']);
        });

        Schema::create('payout_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('payout_id');
            $table->integer('place');
            // As they stand in the file.
            $table->string('code', 60)->nullable();
            $table->string('about', 60)->nullable();
            // None: nobody in this shop knows this parcel.
            $table->unsignedBigInteger('parcel_id')->nullable();
            $table->bigInteger('collected');
            // Delivery or return, and the part for carrying cash.
            $table->bigInteger('charge');
            $table->bigInteger('fee');
            $table->bigInteger('paid');
            // What was not right on the day it was closed.
            $table->jsonb('faults')->default('[]');
            $table->foreign(['shop_id', 'payout_id'])->references(['shop_id', 'id'])->on('payouts')->cascadeOnDelete();
            $table->foreign(['shop_id', 'parcel_id'])->references(['shop_id', 'id'])->on('parcels')->restrictOnDelete();
            $table->unique(['payout_id', 'place']);
            $table->index(['shop_id', 'parcel_id']);
        });

        Schema::create('payout_columns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('courier', 40);
            // Our word => their heading.
            $table->jsonb('columns');
            $table->timestampsTz();
            $table->unique(['shop_id', 'courier']);
        });

        // "The courier is right" or "they will never pay this": the difference is let go.
        Schema::create('payout_accepts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('parcel_id');
            $table->bigInteger('amount');
            $table->string('why', 200);
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('by_name', 80)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign(['shop_id', 'parcel_id'])->references(['shop_id', 'id'])->on('parcels')->restrictOnDelete();
            $table->index(['shop_id', 'parcel_id']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE payouts ADD CONSTRAINT payouts_money CHECK (received BETWEEN 0 AND 100000000000);
            ALTER TABLE payouts ADD CONSTRAINT payouts_state CHECK (CASE state
                WHEN 'open'   THEN closed_at IS NULL AND turned_at IS NULL AND sheet IS NOT NULL
                WHEN 'closed' THEN closed_at IS NOT NULL AND turned_at IS NULL AND sheet IS NULL
                WHEN 'turned' THEN closed_at IS NOT NULL AND turned_at IS NOT NULL AND turned_why IS NOT NULL
                ELSE false END);
            -- One payment of a courier counts once. A wrong one that was turned round may come again.
            CREATE UNIQUE INDEX payouts_reference ON payouts (shop_id, courier, lower(reference)) WHERE state <> 'turned';
            CREATE UNIQUE INDEX payouts_file ON payouts (shop_id, file_hash) WHERE state <> 'turned';
            ALTER TABLE payout_lines ADD CONSTRAINT payout_lines_money CHECK (collected BETWEEN -100000000000 AND 100000000000 AND charge BETWEEN -100000000000 AND 100000000000
                AND fee BETWEEN -100000000000 AND 100000000000 AND paid BETWEEN -100000000000 AND 100000000000);
            ALTER TABLE payout_accepts ADD CONSTRAINT payout_accepts_money CHECK (amount <> 0 AND amount BETWEEN -100000000000 AND 100000000000);

            CREATE OR REPLACE FUNCTION start_payout() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF NEW.state <> 'open' THEN
                        RAISE EXCEPTION 'A payout starts open' USING ERRCODE = 'PS006';
                    END IF;
                    NEW.user_id := public.current_person();
                    NEW.created_at := clock_timestamp();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER start BEFORE INSERT ON payouts FOR EACH ROW EXECUTE FUNCTION start_payout();

            CREATE OR REPLACE FUNCTION move_payout() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF TG_OP = 'DELETE' THEN
                        -- The shop itself may go, with all it has.
                        IF OLD.state <> 'open' AND EXISTS (SELECT 1 FROM public.shops s WHERE s.id = OLD.shop_id) THEN
                            RAISE EXCEPTION 'A closed payout stays' USING ERRCODE = 'PS006';
                        END IF;
                        RETURN OLD;
                    END IF;
                    IF NOT (OLD.state, NEW.state) IN (('open','open'), ('open','closed'), ('closed','turned')) THEN
                        RAISE EXCEPTION 'A payout cannot go from % to %', OLD.state, NEW.state USING ERRCODE = 'PS006';
                    END IF;
                    IF OLD.state <> 'open' AND (NEW.reference, NEW.day, NEW.received) IS DISTINCT FROM (OLD.reference, OLD.day, OLD.received) THEN
                        RAISE EXCEPTION 'A closed payout is not changed' USING ERRCODE = 'PS006';
                    END IF;
                    IF OLD.state = 'open' AND NEW.state = 'closed' THEN
                        IF NOT EXISTS (SELECT 1 FROM public.payout_lines l WHERE l.payout_id = NEW.id) THEN
                            RAISE EXCEPTION 'A payout has lines' USING ERRCODE = 'PS009';
                        END IF;
                        NEW.closed_at := clock_timestamp();
                    ELSIF NEW.state = 'turned' THEN
                        NEW.turned_at := clock_timestamp();
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER move BEFORE UPDATE OR DELETE ON payouts FOR EACH ROW EXECUTE FUNCTION move_payout();

            CREATE OR REPLACE FUNCTION add_payout_line() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF NOT EXISTS (SELECT 1 FROM public.payouts p WHERE p.id = NEW.payout_id AND p.shop_id = NEW.shop_id AND p.shop_id = public.current_shop() AND p.state = 'open') THEN
                        RAISE EXCEPTION 'Lines come only while the payout is open' USING ERRCODE = 'PS006';
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER add BEFORE INSERT ON payout_lines FOR EACH ROW EXECUTE FUNCTION add_payout_line();
            CREATE TRIGGER stamp BEFORE INSERT ON payout_accepts FOR EACH ROW EXECUTE FUNCTION stamp_person();

            -- When no payout speaks of an order any more, its word about the charge goes. What a person wrote stays.
            CREATE OR REPLACE FUNCTION drop_payout_charge() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF OLD.source <> 'payout' AND EXISTS (SELECT 1 FROM public.orders o WHERE o.id = OLD.order_id) THEN
                        RAISE EXCEPTION 'What a person wrote is not taken away' USING ERRCODE = 'PS006';
                    END IF;
                    RETURN OLD;
                END $$;
            CREATE TRIGGER drop_charge BEFORE DELETE ON order_costs FOR EACH ROW EXECUTE FUNCTION drop_payout_charge();
            GRANT DELETE ON order_costs TO poshora_app;

            REVOKE ALL ON FUNCTION start_payout(), move_payout(), add_payout_line(), drop_payout_charge() FROM PUBLIC;
        SQL);

        foreach (self::TABLES as $table) {
            DB::unprepared("
                ALTER TABLE $table ENABLE ROW LEVEL SECURITY;
                CREATE POLICY own_shop ON $table USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
                GRANT SELECT, INSERT ON $table TO poshora_app;
                GRANT USAGE ON SEQUENCE {$table}_id_seq TO poshora_app;
            ");
        }
        DB::unprepared(<<<'SQL'
            GRANT UPDATE (reference, day, received, state, sheet, turned_why, turned_by), DELETE ON payouts TO poshora_app;
            GRANT UPDATE (columns, updated_at) ON payout_columns TO poshora_app;
        SQL);
    }

    public function down(): void
    {
        OlderVersion::refuseIfUsed(OlderVersion::PAYOUTS);

        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
        DB::unprepared('REVOKE DELETE ON order_costs FROM poshora_app; DROP TRIGGER drop_charge ON order_costs; DROP FUNCTION start_payout(), move_payout(), add_payout_line(), drop_payout_charge(); DROP INDEX parcels_own, parcels_courier;');
    }
};
