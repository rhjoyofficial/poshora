<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Names that the service outside still holds for us. Crossed off when it has let go.
        Schema::create('names_to_close', function (Blueprint $table): void {
            $table->string('host', 255)->primary();
            $table->string('outside_id', 64)->nullable();
            $table->timestampTz('since')->useCurrent();
        });

        DB::unprepared("
            GRANT SELECT, INSERT, UPDATE, DELETE ON names_to_close TO poshora_app;

            -- Which of these files no row speaks of. All columns of all tables are searched, so a new one
            -- can not be forgotten. Only the history is left out: there stands what was, and not what is.
            CREATE OR REPLACE FUNCTION unused_files(names text[]) RETURNS SETOF text
                LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS \$\$ DECLARE one text; here text[]; BEGIN
                    FOR one IN SELECT c.relname FROM pg_class c WHERE c.relnamespace = 'public'::regnamespace AND c.relkind = 'r' AND c.relname NOT IN ('audit_entries', 'migrations') ORDER BY c.relname LOOP
                        EXIT WHEN cardinality(names) = 0;
                        EXECUTE format('SELECT array_agg(DISTINCT f.name) FROM public.%I t CROSS JOIN LATERAL regexp_matches(t::text, ''[a-z0-9]{32,}'', ''g'') m JOIN unnest(\$1) f (name) ON f.name = m[1]', one) INTO here USING names;
                        IF here IS NOT NULL THEN
                            names := ARRAY(SELECT n FROM unnest(names) n EXCEPT SELECT h FROM unnest(here) h);
                        END IF;
                    END LOOP;
                    RETURN QUERY SELECT n FROM unnest(names) n;
                END \$\$;

            -- Photos of parcels that went wrong and talks with our help, after a year. The files follow by their names.
            CREATE OR REPLACE FUNCTION forget_old_photos() RETURNS void
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS \$\$ WITH parcels AS (DELETE FROM public.return_photos p WHERE p.created_at < now() - interval '1 year' RETURNING p.name),
                            talks AS (DELETE FROM public.help_messages h WHERE h.created_at < now() - interval '1 year' RETURNING h.photo)
                       INSERT INTO public.lost_photos (name) SELECT name FROM parcels UNION SELECT photo FROM talks WHERE photo IS NOT NULL ON CONFLICT DO NOTHING \$\$;

            REVOKE ALL ON FUNCTION unused_files(text[]), forget_old_photos() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION unused_files(text[]), forget_old_photos() TO poshora_app;
        ");
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION unused_files(text[]); DROP FUNCTION forget_old_photos();');
        Schema::drop('names_to_close');
    }
};
