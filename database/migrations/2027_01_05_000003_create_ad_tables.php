<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('place', 6);
            $table->string('code', 24);
            $table->text('secret')->nullable();
            $table->string('key_end', 4)->nullable();
            $table->string('state', 7)->default('new');
            $table->timestampTz('heard_at')->nullable();
            $table->timestampsTz();
            $table->unique(['shop_id', 'place']);
        });

        Schema::table('shop_fronts', function (Blueprint $table) {
            $table->string('ads_count_on', 9)->default('placed');
            $table->boolean('ads_match')->default(false);
        });

        // Orders that an ad account has to hear about from our server.
        Schema::create('ad_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->string('place', 6);
            $table->boolean('wait_confirm');
            $table->string('state', 7)->default('waiting');
            $table->smallInteger('tries')->default(0);
            $table->text('visit')->nullable();
            // Not rounded to a second: half of the new ones would look as if they were not due yet.
            $table->timestampTz('try_at', 6)->useCurrent();
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign(['shop_id', 'order_id'])->references(['shop_id', 'id'])->on('orders')->cascadeOnDelete();
            $table->unique(['order_id', 'place']);
            $table->index('created_at');
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE ad_accounts ADD CONSTRAINT ad_accounts_code CHECK (
                place = 'meta' AND code ~ '^[0-9]{14,17}$' OR place = 'tiktok' AND code ~ '^[A-Z0-9]{18,24}$' OR place = 'google' AND code ~ '^GTM-[A-Z0-9]{4,12}$' AND secret IS NULL);
            ALTER TABLE ad_accounts ADD CONSTRAINT ad_accounts_state CHECK (state IN ('new','ok','refused'));
            ALTER TABLE shop_fronts ADD CONSTRAINT fronts_ads_count CHECK (ads_count_on IN ('placed','confirmed'));
            ALTER TABLE ad_events ADD CONSTRAINT ad_events_place CHECK (place IN ('meta','tiktok'));
            ALTER TABLE ad_events ADD CONSTRAINT ad_events_state CHECK (state IN ('waiting','sending','sent','failed','late'));
            CREATE INDEX ad_events_open ON ad_events (try_at) WHERE state IN ('waiting','sending');

            -- Hands out what is due, each to one worker only. One that a worker took and
            -- never finished comes again after ten minutes.
            CREATE OR REPLACE FUNCTION ad_events_due(most integer) RETURNS TABLE (shop_id bigint, id bigint)
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ UPDATE public.ad_events e SET state = 'sending', tries = least(e.tries + 1, 1000), try_at = now() + interval '10 minutes'
                       WHERE e.id IN (SELECT w.id FROM public.ad_events w
                                        JOIN public.orders o ON o.id = w.order_id
                                        JOIN public.ad_accounts a ON a.shop_id = w.shop_id AND a.place = w.place AND a.secret IS NOT NULL AND a.state <> 'refused'
                                       WHERE w.state IN ('waiting','sending') AND w.try_at <= now()
                                         AND (NOT w.wait_confirm OR o.state IN ('confirmed','packed','sent','delivered'))
                                       ORDER BY w.try_at LIMIT most FOR UPDATE OF w SKIP LOCKED)
                      RETURNING e.shop_id, e.id $$;

            -- They take nothing older than seven days, and count a second telling only for
            -- two. So an order that did not wait for a yes is told on the first day or never.
            CREATE OR REPLACE FUNCTION forget_ad_events() RETURNS void
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ UPDATE public.ad_events e SET state = 'late', visit = NULL
                       WHERE e.state IN ('waiting','sending') AND e.created_at < now() - CASE WHEN e.wait_confirm THEN interval '6 days 20 hours' ELSE interval '1 day' END;
                      DELETE FROM public.ad_events e WHERE e.created_at < now() - interval '90 days' $$;

            REVOKE ALL ON FUNCTION ad_events_due(integer), forget_ad_events() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION ad_events_due(integer), forget_ad_events() TO poshora_app;

            GRANT SELECT, INSERT, UPDATE, DELETE ON ad_accounts TO poshora_app;
            GRANT SELECT, INSERT ON ad_events TO poshora_app;
            GRANT UPDATE (state, try_at, visit) ON ad_events TO poshora_app;
            GRANT USAGE ON SEQUENCE ad_accounts_id_seq, ad_events_id_seq TO poshora_app;
        SQL);

        foreach (['ad_accounts', 'ad_events'] as $table) {
            DB::unprepared("
                ALTER TABLE $table ENABLE ROW LEVEL SECURITY;
                CREATE POLICY own_shop ON $table USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            ");
        }
    }

    public function down(): void
    {
        if (DB::table('ad_accounts')->exists()) {
            throw new RuntimeException('Shops have connected ad accounts. The older version would lose them.');
        }

        DB::unprepared('DROP FUNCTION ad_events_due(integer), forget_ad_events();');
        Schema::dropIfExists('ad_events');
        Schema::dropIfExists('ad_accounts');
        Schema::table('shop_fronts', fn (Blueprint $table) => $table->dropColumn(['ads_count_on', 'ads_match']));
    }
};
