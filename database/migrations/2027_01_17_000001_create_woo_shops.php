<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A WooCommerce shop that belongs to the same seller.
        Schema::create('woo_shops', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('address', 300);
            // asked = the seller was sent there to say yes, came = the keys are here but not used, checks = the owner
            // came back from there, on = joined, stopped = see fault.
            $table->string('state', 7)->default('asked');
            $table->string('fault', 7)->nullable();
            // Good for one delivery of keys, for a short time. Only its hash is kept.
            $table->char('word_hash', 64)->nullable()->unique();
            $table->timestampTz('word_until')->nullable();
            $table->text('keys')->nullable();
            // Stands in the address to which they come back. Whoever comes with it and is not the owner ends the joining.
            $table->char('back_hash', 64)->unique();
            $table->timestampTz('back_until');
            // Where their shop writes to us, and what it signs with.
            $table->text('door');
            $table->char('door_hash', 64)->unique();
            $table->text('door_secret');
            $table->timestampTz('heard_at')->nullable();
            // The newest order there when it was joined. Only later ones are ours to bring.
            $table->unsignedBigInteger('first_after')->nullable();
            $table->timestampsTz();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE woo_shops ADD CONSTRAINT woo_address CHECK (address ~ '^https://[a-z0-9.-]+(/[^?#[:space:]]*[^/?#[:space:]])?$');
            ALTER TABLE woo_shops ADD CONSTRAINT woo_state CHECK (state IN ('asked','came','checks','on','stopped'));
            ALTER TABLE woo_shops ADD CONSTRAINT woo_fault CHECK ((fault IS NOT NULL) = (state = 'stopped') AND fault IN ('refused','silent','gone'));
            ALTER TABLE woo_shops ADD CONSTRAINT woo_keys CHECK (state IN ('asked','stopped') OR keys IS NOT NULL);
            ALTER TABLE woo_shops ADD CONSTRAINT woo_word CHECK ((word_hash IS NULL) = (word_until IS NULL) AND (word_hash IS NOT NULL) = (state = 'asked'));

            ALTER TABLE woo_shops ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON woo_shops USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            GRANT SELECT, INSERT, UPDATE, DELETE ON woo_shops TO poshora_app;
            GRANT USAGE ON SEQUENCE woo_shops_id_seq TO poshora_app;

            -- To which shop a word or a door belongs. Nobody has signed in when these are asked.
            CREATE OR REPLACE FUNCTION woo_word(name_hash text) RETURNS bigint
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT w.shop_id FROM public.woo_shops w WHERE w.word_hash = name_hash AND w.word_until > now() $$;
            CREATE OR REPLACE FUNCTION woo_door(name_hash text) RETURNS bigint
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT w.shop_id FROM public.woo_shops w WHERE w.door_hash = name_hash $$;
            CREATE OR REPLACE FUNCTION woo_back(name_hash text) RETURNS bigint
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT w.shop_id FROM public.woo_shops w WHERE w.back_hash = name_hash AND w.back_until > now() $$;
            -- Keys that nobody came back for are not kept. A shop that was joined before stays, stopped,
            -- because it knows which orders are still to come.
            CREATE OR REPLACE FUNCTION forget_woo_asks() RETURNS void
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ UPDATE public.woo_shops w SET state = 'stopped', fault = 'refused', keys = NULL, word_hash = NULL, word_until = NULL
                       WHERE w.state IN ('asked','came') AND w.back_until < now() AND w.first_after IS NOT NULL;
                      DELETE FROM public.woo_shops w WHERE w.state IN ('asked','came') AND w.back_until < now() $$;
            REVOKE ALL ON FUNCTION woo_word(text), woo_door(text), woo_back(text), forget_woo_asks() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION woo_word(text), woo_door(text), woo_back(text), forget_woo_asks() TO poshora_app;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('woo_shops')->exists()) {
            throw new RuntimeException('Shops are joined to a WooCommerce shop, which the older version does not know.');
        }
        DB::unprepared('DROP TABLE woo_shops; DROP FUNCTION woo_word(text), woo_door(text), woo_back(text), forget_woo_asks();');
    }
};
