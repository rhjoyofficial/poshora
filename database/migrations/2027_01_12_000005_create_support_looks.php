<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The owner lets us look into the shop, for an hour or a day. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_looks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->smallInteger('hours');
            $table->timestampTz('until');
            $table->timestampTz('ended_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE support_looks ADD CONSTRAINT looks_hours CHECK (hours IN (1, 24));
            CREATE UNIQUE INDEX looks_one_open ON support_looks (shop_id) WHERE ended_at IS NULL;
            CREATE INDEX looks_of_shop ON support_looks (shop_id, id);

            -- Who lets us in, and until when, is not for the website to say.
            CREATE OR REPLACE FUNCTION let_support_in() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF NEW.shop_id IS DISTINCT FROM public.current_shop() OR NOT EXISTS (
                        SELECT FROM public.shop_members m WHERE m.shop_id = NEW.shop_id AND m.user_id = public.current_person() AND m.status = 'active' AND m.role = 'owner'
                    ) THEN
                        RAISE EXCEPTION 'Only the owner lets us in' USING ERRCODE = '42501';
                    END IF;
                    NEW.user_id := public.current_person();
                    NEW.created_at := clock_timestamp();
                    NEW.until := NEW.created_at + make_interval(hours => NEW.hours);
                    NEW.ended_at := NULL;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER let_in BEFORE INSERT ON support_looks FOR EACH ROW EXECUTE FUNCTION let_support_in();

            -- What has ended stays ended.
            CREATE OR REPLACE FUNCTION end_support_look() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    NEW.ended_at := coalesce(OLD.ended_at, least(OLD.until, clock_timestamp()));
                    RETURN NEW;
                END $$;
            CREATE TRIGGER stop BEFORE UPDATE ON support_looks FOR EACH ROW EXECUTE FUNCTION end_support_look();

            REVOKE ALL ON FUNCTION let_support_in(), end_support_look() FROM PUBLIC;
            ALTER TABLE support_looks ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON support_looks USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            GRANT SELECT, INSERT ON support_looks TO poshora_app;
            GRANT UPDATE (ended_at) ON support_looks TO poshora_app;
            GRANT USAGE ON SEQUENCE support_looks_id_seq TO poshora_app;
        SQL);
    }

    public function down(): void
    {
        Schema::drop('support_looks');
        DB::unprepared('DROP FUNCTION let_support_in(), end_support_look();');
    }
};
