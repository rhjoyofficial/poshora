<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shop_domains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('host', 253);
            // example.com, when the shop lives on www.example.com
            $table->string('bare', 253)->nullable();
            $table->string('state', 8)->default('waiting');
            $table->string('reason', 12)->nullable();
            $table->string('outside_id', 64)->nullable();
            $table->boolean('went_outside')->default(false);
            $table->jsonb('found')->nullable();
            $table->smallInteger('misses')->default(0);
            $table->timestampTz('missed_at')->nullable();
            $table->timestampTz('started_at');
            $table->timestampTz('next_check_at')->nullable()->index();
            $table->timestampTz('checked_at')->nullable();
            $table->timestampTz('live_at')->nullable();
            $table->timestampsTz();
            $table->index('host');
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE shop_domains ADD CONSTRAINT domains_state_known CHECK (state IN ('waiting','live','failed'));
            ALTER TABLE shop_domains ADD CONSTRAINT domains_lower_case CHECK (host = lower(host) AND bare = lower(bare));
            -- Many shops may wait for one name. Only one can have it.
            CREATE UNIQUE INDEX domains_one_live_host ON shop_domains (host) WHERE state = 'live';
            CREATE UNIQUE INDEX domains_one_live_bare ON shop_domains (bare) WHERE state = 'live';

            ALTER TABLE shop_domains ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON shop_domains USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            GRANT SELECT, INSERT, UPDATE, DELETE ON shop_domains TO poshora_app;
            GRANT USAGE ON SEQUENCE shop_domains_id_seq TO poshora_app;

            -- The functions below run as the table owner, because no shop is
            -- chosen yet when a buyer arrives or when the clock looks for work.

            -- Which shop answers on this name? Live names only, and nothing else.
            CREATE OR REPLACE FUNCTION shop_for_host(name text) RETURNS TABLE (shop_id bigint, host varchar)
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT d.shop_id, d.host FROM public.shop_domains d
                       WHERE d.state = 'live' AND (d.host = name OR d.bare = name) LIMIT 1 $$;

            -- Hands out the names that are due, each to one worker only.
            CREATE OR REPLACE FUNCTION domains_due(most integer) RETURNS TABLE (shop_id bigint, id bigint)
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ UPDATE public.shop_domains d SET next_check_at = now() + interval '10 minutes'
                       WHERE d.id IN (SELECT w.id FROM public.shop_domains w WHERE w.next_check_at <= now()
                                       ORDER BY w.next_check_at LIMIT most FOR UPDATE SKIP LOCKED)
                      RETURNING d.shop_id, d.id $$;

            -- Does another shop have this name? Asked before it is taken, so that
            -- a stricter look comes first. It says yes or no, never which shop.
            CREATE OR REPLACE FUNCTION domain_is_held(seat bigint) RETURNS boolean
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT EXISTS (SELECT 1 FROM public.shop_domains mine JOIN public.shop_domains d ON d.host = mine.host AND d.id <> mine.id
                                      WHERE mine.id = seat AND mine.shop_id = public.current_shop()
                                        AND (d.state = 'live' OR d.outside_id IS NOT NULL)) $$;

            -- Called once the name was seen pointing to the open shop and was
            -- opened outside for it. The others lose it, but are looked at again
            -- soon and get it back if it points to them.
            CREATE OR REPLACE FUNCTION claim_domain(seat bigint) RETURNS void
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$
                DECLARE mine varchar; lost record; person text;
                BEGIN
                    SELECT d.host INTO mine FROM public.shop_domains d WHERE d.id = seat AND d.shop_id = public.current_shop() AND d.outside_id IS NOT NULL;
                    IF NOT FOUND THEN RETURN; END IF;

                    -- The other shop's log must not name a person from this shop.
                    person := coalesce(current_setting('app.user_id', true), '');
                    PERFORM set_config('app.user_id', '', true);
                    FOR lost IN
                        UPDATE public.shop_domains d
                           SET state = 'failed', reason = 'moved', outside_id = NULL, misses = 0,
                               started_at = now(), next_check_at = now() + interval '5 minutes', updated_at = now()
                         WHERE d.host = mine AND d.id <> seat AND (d.state = 'live' OR d.outside_id IS NOT NULL)
                     RETURNING d.id, d.shop_id, d.host
                    LOOP
                        INSERT INTO public.audit_entries (shop_id, action, subject_type, subject_id, before)
                        VALUES (lost.shop_id, 'domain.lost', 'shop_domains', lost.id, jsonb_build_object('host', lost.host));
                    END LOOP;
                    PERFORM set_config('app.user_id', person, true);
                END $$;

            -- Asked before a name is closed outside. It says yes or no, never which shop.
            CREATE OR REPLACE FUNCTION outside_id_is_used(id text) RETURNS boolean
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT EXISTS (SELECT 1 FROM public.shop_domains d WHERE d.outside_id = $1) $$;

            REVOKE ALL ON FUNCTION shop_for_host(text), domains_due(integer), domain_is_held(bigint), claim_domain(bigint), outside_id_is_used(text) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION shop_for_host(text), domains_due(integer), domain_is_held(bigint), claim_domain(bigint), outside_id_is_used(text) TO poshora_app;
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS shop_for_host(text), domains_due(integer), domain_is_held(bigint), claim_domain(bigint), outside_id_is_used(text)');
        Schema::dropIfExists('shop_domains');
    }
};
