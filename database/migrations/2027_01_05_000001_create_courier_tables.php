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
        Schema::create('courier_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('courier', 12);
            // Locked with the key of this installation. Only the last signs are ever shown.
            $table->text('keys');
            $table->string('key_end', 4);
            // The pickup place at the courier, where it wants one.
            $table->string('place', 40)->nullable();
            $table->string('place_name', 80)->nullable();
            $table->string('state', 8)->default('ready');
            // When other keys took the place of the first ones.
            $table->timestampTz('keys_at')->nullable();
            $table->boolean('usual')->default(false);
            // The address the courier writes to holds a secret name. We look it up by its hash.
            $table->char('door_hash', 64)->unique();
            $table->text('door');
            $table->text('door_secret');
            $table->timestampTz('heard_at')->nullable();
            $table->timestampsTz();
            $table->unique(['shop_id', 'courier']);
            $table->unique(['shop_id', 'id']);
        });

        Schema::create('parcels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            // Empty when the seller gave it to a courier without us and typed the code.
            $table->unsignedBigInteger('account_id')->nullable();
            $table->string('courier', 40);
            // Our own name for this parcel at the courier. A new try gets a new one.
            $table->string('ref', 40);
            $table->string('state', 10)->default('booking');
            $table->string('outside_id', 60)->nullable();
            $table->string('code', 60)->nullable();
            $table->bigInteger('collect')->default(0);
            $table->integer('weight')->default(500);
            $table->string('note', 200)->nullable();
            // Only for a courier that wants the area chosen from its own list.
            $table->string('area_id', 20)->nullable();
            $table->string('area_name', 80)->nullable();
            $table->bigInteger('charge')->nullable();
            // The word the courier used, and what we make of it.
            $table->string('said', 60)->nullable();
            $table->string('phase', 10)->default('waiting');
            $table->timestampTz('said_at')->nullable();
            $table->timestampTz('next_ask_at')->nullable();
            // When a message from the courier last made us ask.
            $table->timestampTz('knocked_at')->nullable();
            // When a person said "I have seen it". News from the courier empties it.
            $table->timestampTz('looked_at')->nullable();
            $table->smallInteger('asked')->default(0);
            // When the courier was really called. The queue can be far behind the tap.
            $table->timestampTz('called_at')->nullable();
            // Why it stopped or needs a person, in our own short words.
            $table->string('reason', 80)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestampsTz();
            $table->foreign(['shop_id', 'order_id'])->references(['shop_id', 'id'])->on('orders')->cascadeOnDelete();
            $table->foreign(['shop_id', 'account_id'])->references(['shop_id', 'id'])->on('courier_accounts')->restrictOnDelete();
            $table->unique(['shop_id', 'ref']);
            $table->unique(['account_id', 'outside_id']);
            $table->index(['order_id', 'id']);
            $table->index(['shop_id', 'state', 'phase']);
            $table->index(['shop_id', 'code']);
        });

        Schema::create('courier_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('account_id');
            $table->char('key', 64);
            $table->string('about', 60)->nullable();
            $table->string('said', 60)->nullable();
            $table->boolean('known')->default(false);
            $table->timestampTz('created_at')->useCurrent()->index();
            $table->foreign(['shop_id', 'account_id'])->references(['shop_id', 'id'])->on('courier_accounts')->cascadeOnDelete();
            $table->unique(['account_id', 'key']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE courier_accounts ADD CONSTRAINT accounts_courier CHECK (courier IN ('steadfast','pathao','redx'));
            ALTER TABLE courier_accounts ADD CONSTRAINT accounts_state CHECK (state IN ('ready','refused'));
            CREATE UNIQUE INDEX accounts_one_usual ON courier_accounts (shop_id) WHERE usual;
            ALTER TABLE parcels ADD CONSTRAINT parcels_state CHECK (state IN ('booking','unsure','booked','refused','cancelled'));
            ALTER TABLE parcels ADD CONSTRAINT parcels_phase CHECK (phase IN ('waiting','moving','handed','delivered','part','back','held','lost','unknown'));
            ALTER TABLE parcels ADD CONSTRAINT parcels_numbers CHECK (collect >= 0 AND weight BETWEEN 1 AND 100000 AND (charge IS NULL OR charge >= 0));
            -- An order is on its way once, never twice.
            CREATE UNIQUE INDEX parcels_one_alive ON parcels (order_id) WHERE state IN ('booking','unsure','booked');
            CREATE INDEX parcels_due ON parcels (next_ask_at) WHERE next_ask_at IS NOT NULL;

            -- The amount at the door is read from the order here, with the order locked,
            -- so it can be neither old nor made up.
            CREATE OR REPLACE FUNCTION start_parcel() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE o public.orders;
                BEGIN
                    SELECT * INTO o FROM public.orders x WHERE x.id = NEW.order_id AND x.shop_id = NEW.shop_id AND x.shop_id = public.current_shop() FOR UPDATE;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'No such order in this shop' USING ERRCODE = 'PS404';
                    END IF;
                    IF o.state NOT IN ('confirmed','packed') AND NOT (NEW.account_id IS NULL AND o.state = 'sent') THEN
                        RAISE EXCEPTION 'This order cannot be given to a courier now' USING ERRCODE = 'PS006';
                    END IF;
                    NEW.collect := o.total - o.paid;
                    NEW.user_id := public.current_person();
                    NEW.created_at := clock_timestamp();
                    NEW.updated_at := NEW.created_at;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER start BEFORE INSERT ON parcels FOR EACH ROW EXECUTE FUNCTION start_parcel();

            CREATE OR REPLACE FUNCTION keep_parcel() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    -- One that is over may give its number back to the same order, and nothing else.
                    IF OLD.state IN ('refused','cancelled') AND NEW.outside_id IS NULL
                       AND to_jsonb(NEW) - 'outside_id' - 'updated_at' = to_jsonb(OLD) - 'outside_id' - 'updated_at' THEN
                        RETURN NEW;
                    END IF;
                    IF OLD.state IN ('refused','cancelled') OR (OLD.state = 'booked' AND NEW.state NOT IN ('booked','cancelled')) THEN
                        RAISE EXCEPTION 'A parcel cannot go from % to %', OLD.state, NEW.state USING ERRCODE = 'PS006';
                    END IF;
                    NEW.updated_at := clock_timestamp();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER keep BEFORE UPDATE ON parcels FOR EACH ROW EXECUTE FUNCTION keep_parcel();

            -- What the courier was told stands still while the parcel is with them.
            CREATE OR REPLACE FUNCTION parcel_keeps_order() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE which bigint := (coalesce(to_jsonb(NEW), to_jsonb(OLD))->>CASE TG_TABLE_NAME WHEN 'orders' THEN 'id' ELSE 'order_id' END)::bigint;
                BEGIN
                    IF EXISTS (SELECT 1 FROM public.parcels p WHERE p.order_id = which AND p.account_id IS NOT NULL AND p.state IN ('booking','unsure','booked'))
                       AND EXISTS (SELECT 1 FROM public.orders o WHERE o.id = which) THEN
                        RAISE EXCEPTION 'The parcel is with the courier' USING ERRCODE = 'PS008';
                    END IF;
                    -- A code typed by hand ends together with its order.
                    IF TG_TABLE_NAME = 'orders' AND to_jsonb(NEW)->>'state' = 'cancelled' THEN
                        UPDATE public.parcels p SET state = 'cancelled' WHERE p.order_id = which AND p.state IN ('booking','unsure','booked');
                    END IF;
                    RETURN CASE TG_OP WHEN 'DELETE' THEN OLD ELSE NEW END;
                END $$;
            CREATE TRIGGER parcel_keeps BEFORE UPDATE ON orders FOR EACH ROW
                WHEN ((NEW.name, NEW.phone, NEW.address, NEW.area, NEW.total, NEW.paid) IS DISTINCT FROM (OLD.name, OLD.phone, OLD.address, OLD.area, OLD.total, OLD.paid)
                      AND NEW.state NOT IN ('delivered','returned') OR NEW.state = 'cancelled' AND OLD.state <> 'cancelled')
                EXECUTE FUNCTION parcel_keeps_order();
            CREATE TRIGGER parcel_keeps BEFORE INSERT OR UPDATE OR DELETE ON order_lines FOR EACH ROW EXECUTE FUNCTION parcel_keeps_order();

            -- The functions below run as the table owner, because no shop is chosen yet
            -- when a courier knocks or when the clock looks for work.
            CREATE OR REPLACE FUNCTION courier_door(name_hash text) RETURNS TABLE (shop_id bigint, id bigint)
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT a.shop_id, a.id FROM public.courier_accounts a WHERE a.door_hash = name_hash $$;

            -- Hands out the parcels that are due, each to one worker only.
            CREATE OR REPLACE FUNCTION parcels_due(most integer) RETURNS TABLE (shop_id bigint, id bigint)
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ UPDATE public.parcels p SET next_ask_at = now() + interval '3 hours'
                       WHERE p.id IN (SELECT w.id FROM public.parcels w JOIN public.courier_accounts a ON a.id = w.account_id AND a.state = 'ready'
                                       WHERE w.next_ask_at <= now() AND w.state IN ('booking','unsure','booked')
                                       ORDER BY w.next_ask_at LIMIT most FOR UPDATE OF w SKIP LOCKED)
                      RETURNING p.shop_id, p.id $$;

            CREATE OR REPLACE FUNCTION forget_courier_messages() RETURNS void
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DELETE FROM public.courier_messages m WHERE m.created_at < now() - interval '90 days' $$;

            REVOKE ALL ON FUNCTION start_parcel(), keep_parcel(), parcel_keeps_order(), courier_door(text), parcels_due(integer), forget_courier_messages() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION courier_door(text), parcels_due(integer), forget_courier_messages() TO poshora_app;

            GRANT SELECT, INSERT, UPDATE, DELETE ON courier_accounts TO poshora_app;
            GRANT SELECT, INSERT ON parcels, courier_messages TO poshora_app;
            GRANT UPDATE (state, outside_id, code, charge, said, phase, said_at, next_ask_at, knocked_at, looked_at, asked, called_at, reason, updated_at) ON parcels TO poshora_app;
            GRANT USAGE ON SEQUENCE courier_accounts_id_seq, parcels_id_seq, courier_messages_id_seq TO poshora_app;
        SQL);

        foreach (['courier_accounts', 'parcels', 'courier_messages'] as $table) {
            DB::unprepared("
                ALTER TABLE $table ENABLE ROW LEVEL SECURITY;
                CREATE POLICY own_shop ON $table USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            ");
        }
    }

    public function down(): void
    {
        OlderVersion::refuseIfUsed(OlderVersion::COURIERS_SMS_ADS);

        DB::unprepared('DROP TRIGGER parcel_keeps ON orders; DROP TRIGGER parcel_keeps ON order_lines;');
        foreach (['courier_messages', 'parcels', 'courier_accounts'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::unprepared('DROP FUNCTION start_parcel(), keep_parcel(), parcel_keeps_order(), courier_door(text), parcels_due(integer), forget_courier_messages();');
    }
};
