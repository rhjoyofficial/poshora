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
        // A table, a seat, an appointment. Somebody asks for it and the shop calls back. No order and no money.
        Schema::create('bookings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('title', 80);
            $table->string('name', 80);
            $table->string('phone', 20);
            $table->date('day')->nullable();
            $table->time('at_time')->nullable();
            $table->smallInteger('people')->nullable();
            $table->string('message', 500)->nullable();
            // The day it is for, or the day it came. One number has one line for each day.
            $table->date('for_day');
            $table->string('state', 12)->default('new');
            $table->boolean('wrote_again')->default(false);
            $table->jsonb('again')->default('[]');
            // So many more came after that.
            $table->integer('not_kept')->default(0);
            $table->string('note', 300)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->unique(['shop_id', 'phone', 'for_day']);
            $table->index(['shop_id', 'for_day']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE bookings ADD CONSTRAINT bookings_state CHECK (state IN ('new', 'called', 'agreed', 'done', 'not_coming'));
            ALTER TABLE bookings ADD CONSTRAINT bookings_people CHECK (people BETWEEN 1 AND 999);
            ALTER TABLE bookings ADD CONSTRAINT bookings_again CHECK (jsonb_typeof(again) = 'array' AND jsonb_array_length(again) <= 11);
            CREATE INDEX bookings_wait ON bookings (shop_id, id) WHERE state = 'new' OR wrote_again;

            ALTER TABLE bookings ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON bookings USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            GRANT SELECT, INSERT, DELETE ON bookings TO poshora_app;
            -- What the visitor wrote stays as it was written.
            GRANT UPDATE (state, wrote_again, again, not_kept, note, updated_at) ON bookings TO poshora_app;
            GRANT USAGE ON SEQUENCE bookings_id_seq TO poshora_app;

            -- Names and numbers of people are not kept for ever.
            CREATE OR REPLACE FUNCTION forget_old_bookings() RETURNS void
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DELETE FROM public.bookings WHERE for_day < current_date - 400 AND created_at < now() - interval '400 days' $$;
            REVOKE ALL ON FUNCTION forget_old_bookings() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION forget_old_bookings() TO poshora_app;
            SQL);
    }

    public function down(): void
    {
        OlderVersion::refuseIfSites();
        DB::unprepared('DROP FUNCTION forget_old_bookings()');
        Schema::drop('bookings');
    }
};
