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
        // A page or a WhatsApp number that writes to us.
        Schema::create('inbox_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('place', 10);
            $table->string('outside_id', 30);
            $table->string('name', 120);
            $table->text('secret');
            $table->string('state', 10)->default('ok');
            // The owner said once that replies which cost money may go.
            $table->boolean('paid_ok')->default(false);
            $table->timestampTz('heard_at')->nullable();
            $table->timestampsTz();
            $table->unique(['shop_id', 'id']);
            // One page belongs to one shop, or a message would not know where to go.
            $table->unique(['place', 'outside_id']);
        });

        Schema::create('chats', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('line_id');
            $table->string('person', 160);
            $table->string('name', 120)->nullable();
            $table->string('phone', 20)->nullable();
            $table->string('ad_id', 30)->nullable();
            $table->unsignedBigInteger('campaign_id')->nullable();
            $table->unsignedInteger('unread')->default(0);
            $table->timestampTz('last_in')->nullable();
            $table->timestampTz('last_at')->useCurrent();
            $table->string('last_text', 160)->nullable();
            $table->string('last_kind', 10)->nullable();
            $table->boolean('last_from_us')->default(false);
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign(['shop_id', 'line_id'])->references(['shop_id', 'id'])->on('inbox_lines')->cascadeOnDelete();
            $table->unique(['shop_id', 'id']);
            $table->unique(['line_id', 'person']);
        });

        Schema::create('chat_messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('chat_id');
            $table->string('outside_id', 300)->nullable();
            $table->uuid('once_key')->nullable();
            $table->boolean('from_us');
            $table->string('by_name', 80)->nullable();
            $table->string('kind', 10);
            $table->text('body')->nullable();
            $table->string('photo', 40)->nullable();
            // Where the picture can still be fetched. Empty as soon as it was, or cannot be.
            $table->text('photo_from')->nullable();
            $table->string('state', 10);
            $table->string('fault', 20)->nullable();
            $table->boolean('charged')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign(['shop_id', 'chat_id'])->references(['shop_id', 'id'])->on('chats')->cascadeOnDelete();
        });

        // Names of pictures whose message is gone. The clock takes the files away.
        Schema::create('lost_photos', function (Blueprint $table) {
            $table->string('name', 40)->primary();
        });

        // How many answers of a number went out in a month. On its own, so that it stays when a chat or the whole number is taken off.
        Schema::create('inbox_sent', function (Blueprint $table) {
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('number', 30);
            $table->date('month');
            $table->integer('sent')->default(0);
            $table->primary(['shop_id', 'number', 'month']);
        });

        Schema::table('orders', fn (Blueprint $table) => $table->unsignedBigInteger('chat_id')->nullable());

        DB::unprepared(<<<'SQL'
            ALTER TABLE inbox_lines ADD CONSTRAINT inbox_lines_known CHECK (place IN ('messenger','whatsapp') AND state IN ('ok','refused') AND outside_id ~ '^[0-9]{5,30}$');
            ALTER TABLE chats ADD CONSTRAINT chats_campaign FOREIGN KEY (shop_id, campaign_id) REFERENCES campaigns (shop_id, id);
            CREATE INDEX chats_newest ON chats (shop_id, last_at DESC, id DESC);
            CREATE INDEX chats_waiting ON chats (shop_id) WHERE unread > 0;
            CREATE INDEX chats_phone ON chats (shop_id, phone) WHERE phone IS NOT NULL;
            CREATE INDEX chats_old ON chats (last_at);
            ALTER TABLE chat_messages ADD CONSTRAINT chat_messages_known CHECK (
                kind IN ('text','photo','voice','video','file','sticker','place','other')
                AND (kind <> 'text' OR body IS NOT NULL) AND length(body) <= 5000
                AND (from_us AND state IN ('sending','unsure','sent','delivered','read','failed') OR NOT from_us AND state = 'here'));
            CREATE UNIQUE INDEX chat_messages_once ON chat_messages (shop_id, outside_id) WHERE outside_id IS NOT NULL;
            CREATE UNIQUE INDEX chat_messages_key ON chat_messages (shop_id, once_key) WHERE once_key IS NOT NULL;
            CREATE INDEX chat_messages_talk ON chat_messages (chat_id, created_at, id);
            ALTER TABLE orders ADD CONSTRAINT orders_chat FOREIGN KEY (shop_id, chat_id) REFERENCES chats (shop_id, id) ON DELETE SET NULL (chat_id);
            CREATE INDEX orders_chat ON orders (shop_id, chat_id) WHERE chat_id IS NOT NULL;

            CREATE OR REPLACE FUNCTION time_chat_message() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    -- A clock that runs ahead must not keep a window open or a chat on top.
                    NEW.created_at := least(NEW.created_at, clock_timestamp());
                    RETURN NEW;
                END $$;
            CREATE TRIGGER clock BEFORE INSERT ON chat_messages FOR EACH ROW EXECUTE FUNCTION time_chat_message();

            CREATE OR REPLACE FUNCTION add_chat_message() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    UPDATE chats SET
                        last_text = CASE WHEN last_kind IS NULL OR NEW.created_at >= last_at THEN left(NEW.body, 160) ELSE last_text END,
                        last_from_us = CASE WHEN last_kind IS NULL OR NEW.created_at >= last_at THEN NEW.from_us ELSE last_from_us END,
                        last_at = CASE WHEN last_kind IS NULL THEN NEW.created_at ELSE greatest(last_at, NEW.created_at) END,
                        last_kind = CASE WHEN last_kind IS NULL OR NEW.created_at >= last_at THEN NEW.kind ELSE last_kind END,
                        last_in = CASE WHEN NEW.from_us THEN last_in ELSE greatest(last_in, NEW.created_at) END,
                        unread = CASE WHEN NOT NEW.from_us THEN unread + 1 WHEN last_in IS NULL OR NEW.created_at >= last_in THEN 0 ELSE unread END
                     WHERE id = NEW.chat_id AND shop_id = NEW.shop_id;
                    RETURN NULL;
                END $$;
            CREATE TRIGGER add AFTER INSERT ON chat_messages FOR EACH ROW EXECUTE FUNCTION add_chat_message();

            CREATE OR REPLACE FUNCTION count_chat_answer() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    INSERT INTO inbox_sent AS s (shop_id, number, month, sent)
                    SELECT l.shop_id, l.outside_id, date_trunc('month', NEW.created_at AT TIME ZONE 'Asia/Dhaka')::date, CASE WHEN NEW.state = 'failed' THEN -1 ELSE 1 END
                      FROM chats c JOIN inbox_lines l ON l.id = c.line_id
                     WHERE c.id = NEW.chat_id AND c.shop_id = NEW.shop_id AND l.place = 'whatsapp'
                    ON CONFLICT (shop_id, number, month) DO UPDATE SET sent = s.sent + excluded.sent;
                    RETURN NULL;
                END $$;
            CREATE TRIGGER count AFTER INSERT ON chat_messages FOR EACH ROW WHEN (NEW.once_key IS NOT NULL AND NEW.state <> 'failed') EXECUTE FUNCTION count_chat_answer();
            CREATE TRIGGER uncount AFTER UPDATE OF state ON chat_messages FOR EACH ROW WHEN (NEW.once_key IS NOT NULL AND (OLD.state = 'failed') <> (NEW.state = 'failed')) EXECUTE FUNCTION count_chat_answer();

            CREATE OR REPLACE FUNCTION lose_chat_photo() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    INSERT INTO lost_photos (name) VALUES (OLD.photo) ON CONFLICT DO NOTHING;
                    RETURN NULL;
                END $$;
            CREATE TRIGGER lose AFTER DELETE ON chat_messages FOR EACH ROW WHEN (OLD.photo IS NOT NULL) EXECUTE FUNCTION lose_chat_photo();

            -- These run as the owner of the tables, because no shop is chosen yet.
            CREATE OR REPLACE FUNCTION inbox_door(at text, outside text) RETURNS TABLE (shop_id bigint, id bigint)
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT l.shop_id, l.id FROM public.inbox_lines l WHERE l.place = at AND l.outside_id = outside $$;
            CREATE OR REPLACE FUNCTION forget_chats() RETURNS void
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DELETE FROM public.chats WHERE last_at < now() - interval '180 days' $$;
            REVOKE ALL ON FUNCTION time_chat_message(), add_chat_message(), count_chat_answer(), lose_chat_photo(), inbox_door(text, text), forget_chats() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION inbox_door(text, text), forget_chats() TO poshora_app;

            ALTER TABLE shops DROP CONSTRAINT shops_menus;
            ALTER TABLE shops ADD CONSTRAINT shops_menus CHECK (jsonb_typeof(menus_off) = 'array'
                AND menus_off <@ '["inbox","products","stock","reviews","customers","couriers","returns","payouts","purchases","accounts","offers","look","staff"]'::jsonb);

            ALTER TABLE inbox_lines ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON inbox_lines USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            ALTER TABLE chats ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON chats USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            ALTER TABLE chat_messages ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON chat_messages USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            GRANT SELECT, INSERT, DELETE, UPDATE (name, secret, state, paid_ok, heard_at, updated_at) ON inbox_lines TO poshora_app;
            GRANT SELECT, INSERT, DELETE, UPDATE (person, name, phone, ad_id, campaign_id, unread) ON chats TO poshora_app;
            GRANT SELECT, INSERT, UPDATE (outside_id, state, fault, charged, photo, photo_from) ON chat_messages TO poshora_app;
            ALTER TABLE inbox_sent ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON inbox_sent USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            -- Only the counting function above writes here: nobody makes room for free answers by hand.
            GRANT SELECT ON inbox_sent TO poshora_app;
            GRANT SELECT, DELETE ON lost_photos TO poshora_app;
            GRANT UPDATE (chat_id) ON orders TO poshora_app;
            GRANT USAGE ON SEQUENCE inbox_lines_id_seq, chats_id_seq, chat_messages_id_seq TO poshora_app;
        SQL);
    }

    public function down(): void
    {
        OlderVersion::refuseIfUsed(['inbox_lines']);

        DB::unprepared('ALTER TABLE orders DROP CONSTRAINT orders_chat; DROP INDEX orders_chat;');
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('chat_id'));
        foreach (['chat_messages', 'chats', 'inbox_lines', 'inbox_sent', 'lost_photos'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::unprepared('DROP FUNCTION time_chat_message(), add_chat_message(), count_chat_answer(), lose_chat_photo(), inbox_door(text, text), forget_chats();');
        DB::unprepared(<<<'SQL'
            UPDATE shops SET menus_off = menus_off - 'inbox' WHERE menus_off @> '["inbox"]';
            ALTER TABLE shops DROP CONSTRAINT shops_menus;
            ALTER TABLE shops ADD CONSTRAINT shops_menus CHECK (jsonb_typeof(menus_off) = 'array'
                AND menus_off <@ '["products","stock","reviews","customers","couriers","returns","payouts","purchases","accounts","offers","look","staff"]'::jsonb);
        SQL);
    }
};
