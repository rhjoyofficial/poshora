<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Only texts the owner has changed. The others come from the language file.
        Schema::create('message_texts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('news', 10);
            $table->string('text', 300);
            $table->timestampsTz();
            $table->unique(['shop_id', 'news']);
        });

        Schema::create('sent_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->string('news', 10);
            $table->string('phone', 16);
            $table->text('text');
            $table->smallInteger('parts');
            $table->string('state', 8)->default('waiting');
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('sent_at')->nullable();
            $table->foreign(['shop_id', 'order_id'])->references(['shop_id', 'id'])->on('orders')->cascadeOnDelete();
            $table->index(['shop_id', 'created_at']);
            $table->index('created_at');
            $table->index(['order_id', 'id']);
        });

        // Phones that want no SMS from this shop.
        Schema::create('no_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('phone', 16);
            $table->string('by', 5);
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['shop_id', 'phone']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE message_texts ADD CONSTRAINT texts_news CHECK (news IN ('confirmed','sent','delivered','ask'));
            ALTER TABLE sent_messages ADD CONSTRAINT messages_news CHECK (news IN ('confirmed','sent','delivered','ask'));
            ALTER TABLE sent_messages ADD CONSTRAINT messages_state CHECK (state IN ('waiting','sending','sent','failed','stopped'));
            ALTER TABLE sent_messages ADD CONSTRAINT messages_parts CHECK (parts BETWEEN 1 AND 20);
            ALTER TABLE no_messages ADD CONSTRAINT no_messages_by CHECK (by IN ('buyer','shop'));
            -- The same news about the same order goes out once.
            CREATE UNIQUE INDEX messages_once ON sent_messages (order_id, news) WHERE state IN ('waiting','sending','sent');
            CREATE INDEX messages_open ON sent_messages (created_at) WHERE state IN ('waiting','sending');

            -- The phone comes from the order, never from whoever asks for the message.
            CREATE OR REPLACE FUNCTION start_message() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    SELECT o.phone INTO NEW.phone FROM public.orders o WHERE o.id = NEW.order_id AND o.shop_id = NEW.shop_id AND o.shop_id = public.current_shop();
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'No such order in this shop' USING ERRCODE = 'PS404';
                    END IF;
                    NEW.state := 'waiting';
                    NEW.sent_at := NULL;
                    NEW.user_id := public.current_person();
                    NEW.created_at := clock_timestamp();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER start BEFORE INSERT ON sent_messages FOR EACH ROW EXECUTE FUNCTION start_message();

            CREATE OR REPLACE FUNCTION stamp_no_message() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    NEW.user_id := public.current_person();
                    NEW.created_at := clock_timestamp();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER stamp BEFORE INSERT ON no_messages FOR EACH ROW EXECUTE FUNCTION stamp_no_message();

            -- News that waited a quarter of an hour is old. It is given back to a person
            -- instead of going out by surprise when a stopped worker starts again.
            CREATE OR REPLACE FUNCTION give_up_messages() RETURNS void
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ UPDATE public.sent_messages m SET state = 'failed' WHERE m.state IN ('waiting','sending') AND m.created_at < now() - interval '15 minutes' $$;

            CREATE OR REPLACE FUNCTION forget_messages() RETURNS void
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DELETE FROM public.sent_messages m WHERE m.created_at < now() - interval '90 days' $$;

            REVOKE ALL ON FUNCTION start_message(), stamp_no_message(), give_up_messages(), forget_messages() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION give_up_messages(), forget_messages() TO poshora_app;

            GRANT SELECT, INSERT, UPDATE, DELETE ON message_texts TO poshora_app;
            GRANT SELECT, INSERT, DELETE ON no_messages TO poshora_app;
            GRANT SELECT, INSERT ON sent_messages TO poshora_app;
            GRANT UPDATE (state, sent_at) ON sent_messages TO poshora_app;
            GRANT USAGE ON SEQUENCE message_texts_id_seq, sent_messages_id_seq, no_messages_id_seq TO poshora_app;
        SQL);

        foreach (['message_texts', 'sent_messages', 'no_messages'] as $table) {
            DB::unprepared("
                ALTER TABLE $table ENABLE ROW LEVEL SECURITY;
                CREATE POLICY own_shop ON $table USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            ");
        }
    }

    public function down(): void
    {
        // Losing this list would send messages to people who said no.
        if (DB::table('no_messages')->exists() || DB::table('message_texts')->exists()) {
            throw new RuntimeException('There are message texts or people who want no messages. The older version would lose them.');
        }

        foreach (['no_messages', 'sent_messages', 'message_texts'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::unprepared('DROP FUNCTION start_message(), stamp_no_message(), give_up_messages(), forget_messages();');
    }
};
