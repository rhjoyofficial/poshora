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
            $table->timestampTz('ad_at')->nullable();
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
            // The buyer wrote it again in other words.
            $table->timestampTz('edited_at', 6)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign(['shop_id', 'chat_id'])->references(['shop_id', 'id'])->on('chats')->cascadeOnDelete();
        });

        // Names of pictures whose message is gone. The clock takes the files away.
        Schema::create('lost_photos', function (Blueprint $table) {
            $table->string('name', 40)->primary();
        });

        // A talk that was deleted stays deleted, also when they post the same thing again. Only a sign of the person is kept, and not for long.
        Schema::create('gone_chats', function (Blueprint $table) {
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('line_id');
            $table->char('person_sign', 64);
            $table->timestampTz('gone_at', 6);
            $table->primary(['line_id', 'person_sign']);
        });

        // A message that was changed or taken back before it reached us. Kept until the message comes, and never long.
        Schema::create('early_changes', function (Blueprint $table) {
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('line_id');
            $table->string('outside_id', 300);
            $table->string('who', 200)->nullable();
            $table->string('number', 20)->nullable();
            $table->text('words')->nullable();
            $table->timestampTz('said_at', 6);
            $table->timestampTz('created_at')->useCurrent();
            $table->primary(['line_id', 'outside_id']);
            $table->foreign(['shop_id', 'line_id'])->references(['shop_id', 'id'])->on('inbox_lines')->cascadeOnDelete();
        });

        // How many answers of a number went out in a month. It belongs to the number and to no shop: the number can be taken off and put into another one.
        Schema::create('inbox_sent', function (Blueprint $table) {
            $table->string('number', 30);
            $table->date('month');
            $table->integer('sent')->default(0);
            $table->primary(['number', 'month']);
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
                kind IN ('text','photo','voice','video','file','sticker','place','other','gone')
                AND (kind <> 'text' OR body IS NOT NULL) AND length(body) <= 5000
                AND (from_us AND state IN ('sending','unsure','sent','delivered','read','failed') OR NOT from_us AND state = 'here'));
            CREATE UNIQUE INDEX chat_messages_once ON chat_messages (shop_id, outside_id) WHERE outside_id IS NOT NULL;
            -- A picture belongs to one message, or the end of that message would take the picture of another one along.
            CREATE UNIQUE INDEX chat_messages_photo ON chat_messages (photo) WHERE photo IS NOT NULL;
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
                        -- Somebody who answers has read it, also when the question reaches us after the answer. An automatic greeting comes back within seconds, and nobody has read anything then.
                        unread = CASE WHEN NOT NEW.from_us AND last_from_us AND last_kind IS NOT NULL AND last_at >= NEW.created_at + interval '15 seconds' THEN unread
                                      WHEN NOT NEW.from_us THEN unread + 1
                                      WHEN last_in IS NULL OR NEW.created_at >= last_in + CASE WHEN NEW.once_key IS NULL THEN interval '15 seconds' ELSE interval '0' END THEN 0
                                      ELSE unread END
                     WHERE id = NEW.chat_id AND shop_id = NEW.shop_id;
                    RETURN NULL;
                END $$;
            CREATE TRIGGER add AFTER INSERT ON chat_messages FOR EACH ROW EXECUTE FUNCTION add_chat_message();

            CREATE OR REPLACE FUNCTION count_chat_answer() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    INSERT INTO inbox_sent AS s (number, month, sent)
                    SELECT l.outside_id, date_trunc('month', NEW.created_at AT TIME ZONE 'Asia/Dhaka')::date, CASE WHEN NEW.state = 'failed' THEN -1 ELSE 1 END
                      FROM chats c JOIN inbox_lines l ON l.id = c.line_id
                     WHERE c.id = NEW.chat_id AND c.shop_id = NEW.shop_id AND l.place = 'whatsapp'
                    ON CONFLICT (number, month) DO UPDATE SET sent = s.sent + excluded.sent;
                    RETURN NULL;
                END $$;
            CREATE TRIGGER count AFTER INSERT ON chat_messages FOR EACH ROW WHEN (NEW.once_key IS NOT NULL AND NEW.state <> 'failed') EXECUTE FUNCTION count_chat_answer();
            CREATE TRIGGER uncount AFTER UPDATE OF state ON chat_messages FOR EACH ROW WHEN (NEW.once_key IS NOT NULL AND (OLD.state = 'failed') <> (NEW.state = 'failed')) EXECUTE FUNCTION count_chat_answer();

            CREATE OR REPLACE FUNCTION guard_chat_state() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    -- What has arrived did not fail. Else the count of free answers could be turned back.
                    IF OLD.state NOT IN ('sending','unsure','sent') OR NOT NEW.from_us THEN
                        RAISE EXCEPTION 'This answer cannot fail any more' USING ERRCODE = 'PS006';
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER guard BEFORE UPDATE OF state ON chat_messages FOR EACH ROW WHEN (NEW.state = 'failed' AND OLD.state <> 'failed') EXECUTE FUNCTION guard_chat_state();

            CREATE OR REPLACE FUNCTION apply_chat_change(one chat_messages, words text, said_at timestamptz, is_news boolean) RETURNS void
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF one.kind = 'gone' OR (words IS NOT NULL AND (words = one.body OR said_at < one.edited_at)) THEN
                        RETURN;
                    END IF;
                    IF words IS NULL THEN
                        INSERT INTO lost_photos (name) SELECT one.photo WHERE one.photo IS NOT NULL ON CONFLICT DO NOTHING;
                        UPDATE chat_messages SET kind = 'gone', body = NULL, photo = NULL, photo_from = NULL WHERE id = one.id;
                    ELSE
                        UPDATE chat_messages SET body = words, edited_at = said_at WHERE id = one.id;
                    END IF;
                    -- "3 pieces" in place of "2 pieces" is news, also for somebody who has read the first.
                    UPDATE chats SET unread = unread + CASE WHEN words IS NULL OR NOT is_news THEN 0 ELSE 1 END,
                        last_text = CASE WHEN last_at = one.created_at AND NOT last_from_us THEN left(words, 160) ELSE last_text END,
                        last_kind = CASE WHEN last_at = one.created_at AND NOT last_from_us AND words IS NULL THEN 'gone' ELSE last_kind END
                     WHERE id = one.chat_id AND shop_id = one.shop_id;
                END $$;

            -- The website may not change a word that was said. Only this, and only for the buyer who said it.
            CREATE OR REPLACE FUNCTION change_chat_message(line bigint, who text, number text, outside text, words text, said_at timestamptz) RETURNS void
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE one chat_messages; found_one boolean := false; BEGIN
                    IF NOT EXISTS (SELECT 1 FROM inbox_lines l WHERE l.id = line AND l.shop_id = current_shop()) THEN
                        RETURN;
                    END IF;
                    PERFORM pg_advisory_xact_lock(hashtextextended(line || ' ' || outside, 11));
                    -- Pictures sent together are several lines here, and are taken back together.
                    FOR one IN SELECT m.* FROM chat_messages m JOIN chats c ON c.id = m.chat_id AND c.shop_id = m.shop_id
                                WHERE m.shop_id = current_shop() AND c.line_id = line AND NOT m.from_us AND (c.person IN (who, number) OR c.phone = number)
                                  AND (m.outside_id = outside OR (words IS NULL AND m.outside_id = ANY (ARRAY(SELECT outside || '#' || n FROM generate_series(1, 30) n))))
                                ORDER BY m.id FOR UPDATE OF m LOOP
                        found_one := true;
                        PERFORM apply_chat_change(one, words, said_at, true);
                    END LOOP;
                    -- It can overtake its message, or some pictures of it, so what was taken back is remembered either way. What belongs to a talk that the shop deleted is not kept.
                    IF (NOT found_one OR words IS NULL) AND NOT EXISTS (SELECT 1 FROM gone_chats g WHERE g.line_id = line AND (words IS NOT NULL OR g.gone_at >= said_at) AND g.person_sign IN (encode(sha256(convert_to(who, 'UTF8')), 'hex'), encode(sha256(convert_to(number, 'UTF8')), 'hex'))) THEN
                        INSERT INTO early_changes AS e (shop_id, line_id, outside_id, who, number, words, said_at) VALUES (current_shop(), line, outside, who, number, words, said_at)
                        ON CONFLICT (line_id, outside_id) DO UPDATE SET who = excluded.who, number = excluded.number, words = excluded.words, said_at = excluded.said_at
                         WHERE e.words IS NOT NULL AND (excluded.words IS NULL OR excluded.said_at >= e.said_at);
                    END IF;
                END $$;

            CREATE OR REPLACE FUNCTION meet_early_change() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE c chats; e early_changes; first_id text := regexp_replace(NEW.outside_id, '#[0-9]+$', ''); BEGIN
                    SELECT * INTO c FROM chats WHERE id = NEW.chat_id AND shop_id = NEW.shop_id;
                    PERFORM pg_advisory_xact_lock(hashtextextended(c.line_id || ' ' || first_id, 11));
                    SELECT * INTO e FROM early_changes x WHERE x.line_id = c.line_id AND x.outside_id IN (NEW.outside_id, first_id) AND (c.person IN (x.who, x.number) OR c.phone = x.number)
                                       AND (x.words IS NULL OR x.outside_id = NEW.outside_id);
                    IF e.line_id IS NOT NULL THEN
                        PERFORM apply_chat_change(NEW, e.words, e.said_at, false);
                        -- Words have done their work and go. One that was taken back stays, because more pictures of it can follow.
                        DELETE FROM early_changes x WHERE x.line_id = e.line_id AND x.outside_id = e.outside_id AND x.words IS NOT NULL;
                    END IF;
                    RETURN NULL;
                END $$;
            -- By name after "add", so that the talk knows the message already.
            CREATE TRIGGER early AFTER INSERT ON chat_messages FOR EACH ROW WHEN (NOT NEW.from_us AND NEW.outside_id IS NOT NULL) EXECUTE FUNCTION meet_early_change();

            CREATE OR REPLACE FUNCTION note_gone_chat() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    INSERT INTO gone_chats AS g (shop_id, line_id, person_sign, gone_at)
                    SELECT OLD.shop_id, OLD.line_id, encode(sha256(convert_to(sign, 'UTF8')), 'hex'), clock_timestamp()
                      FROM (SELECT OLD.person AS sign UNION SELECT OLD.phone WHERE OLD.phone IS NOT NULL) signs
                    ON CONFLICT (line_id, person_sign) DO UPDATE SET gone_at = excluded.gone_at;
                    DELETE FROM early_changes x WHERE x.line_id = OLD.line_id AND (x.who = OLD.person OR x.number IN (OLD.person, OLD.phone));
                    RETURN NULL;
                END $$;
            CREATE TRIGGER gone AFTER DELETE ON chats FOR EACH ROW EXECUTE FUNCTION note_gone_chat();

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
                AS $$
                    DELETE FROM public.chats WHERE last_at < now() - interval '180 days';
                    -- They try to deliver a post again for a few days, not longer.
                    DELETE FROM public.gone_chats WHERE gone_at < now() - interval '14 days';
                    DELETE FROM public.early_changes WHERE created_at < now() - interval '7 days';
                    DELETE FROM public.inbox_sent WHERE month < now() - interval '13 months';
                $$;
            REVOKE ALL ON FUNCTION time_chat_message(), add_chat_message(), count_chat_answer(), guard_chat_state(), apply_chat_change(chat_messages, text, timestamptz, boolean), change_chat_message(bigint, text, text, text, text, timestamptz), meet_early_change(), note_gone_chat(), lose_chat_photo(), inbox_door(text, text), forget_chats() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION inbox_door(text, text), forget_chats(), change_chat_message(bigint, text, text, text, text, timestamptz) TO poshora_app;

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
            -- When a buyer wrote last opens the window for answers, so only a message can say it.
            GRANT SELECT, DELETE, INSERT (shop_id, line_id, person, name, phone, ad_id, ad_at, campaign_id, created_at), UPDATE (person, name, phone, ad_id, ad_at, campaign_id, unread) ON chats TO poshora_app;
            GRANT SELECT, INSERT (shop_id, chat_id, outside_id, once_key, from_us, by_name, kind, body, photo_from, state, created_at), UPDATE (outside_id, state, fault, charged, photo, photo_from) ON chat_messages TO poshora_app;
            ALTER TABLE gone_chats ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON gone_chats USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            GRANT SELECT ON gone_chats TO poshora_app;
            ALTER TABLE early_changes ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON early_changes USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            GRANT SELECT ON early_changes TO poshora_app;
            ALTER TABLE inbox_sent ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_number ON inbox_sent USING (EXISTS (SELECT 1 FROM inbox_lines l WHERE l.outside_id = number AND l.place = 'whatsapp' AND l.shop_id = current_shop()));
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
        DB::unprepared('DROP FUNCTION apply_chat_change(chat_messages, text, timestamptz, boolean);');
        foreach (['chat_messages', 'chats', 'early_changes', 'inbox_sent', 'inbox_lines', 'gone_chats', 'lost_photos'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::unprepared('DROP FUNCTION time_chat_message(), add_chat_message(), count_chat_answer(), guard_chat_state(), change_chat_message(bigint, text, text, text, text, timestamptz), meet_early_change(), note_gone_chat(), lose_chat_photo(), inbox_door(text, text), forget_chats();');
        DB::unprepared(<<<'SQL'
            UPDATE shops SET menus_off = menus_off - 'inbox' WHERE menus_off @> '["inbox"]';
            ALTER TABLE shops DROP CONSTRAINT shops_menus;
            ALTER TABLE shops ADD CONSTRAINT shops_menus CHECK (jsonb_typeof(menus_off) = 'array'
                AND menus_off <@ '["products","stock","reviews","customers","couriers","returns","payouts","purchases","accounts","offers","look","staff"]'::jsonb);
        SQL);
    }
};
