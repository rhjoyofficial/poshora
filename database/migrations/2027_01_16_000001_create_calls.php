<?php

use App\Support\ChangeFunction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const DROP = [
        ['buyer bigint;', 'buyer bigint; home bigint; numbers text[];'],
        ['RETURNING o.customer_id INTO buyer;', 'RETURNING o.customer_id, o.shop_id, ARRAY[o.phone, o.phone2, (SELECT k.phone FROM public.customers k WHERE k.id = o.customer_id)]::text[] || ARRAY(SELECT c.phone FROM public.calls c WHERE c.shop_id = o.shop_id AND c.order_id = o.id)::text[] INTO buyer, home, numbers;'],
        ["ELSIF what = 'products' THEN", "PERFORM public.forget_calls_of(home, numbers); ELSIF what = 'products' THEN"],
    ];

    public function up(): void
    {
        // The number of the shop. Each one is registered on papers, so a person gives it with calls:line. Once given it is not changed by the website.
        Schema::create('call_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('number', 20)->unique();
            // Whom to ring when somebody calls, in this order.
            $table->jsonb('ring')->default('[]');
            $table->boolean('record')->default(false);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
        });

        Schema::create('calls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            // Ours, told to the company, so that a lost answer can be asked for.
            $table->uuid('key')->unique();
            $table->string('way', 3);
            // Empty when somebody hides the number.
            $table->string('phone', 20)->nullable();
            $table->unsignedBigInteger('order_id')->nullable();
            // Who called, or who took the call.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('state', 8)->default('starting');
            // The longest it may last, and what was held for it.
            $table->smallInteger('minutes')->default(0);
            $table->unsignedBigInteger('held_move')->nullable();
            $table->integer('seconds')->default(0);
            // The company was told to record this one, after the notice.
            $table->boolean('record')->default(false);
            // There was a recording and it was deleted. It is never fetched again.
            $table->boolean('sound_gone')->default(false);
            // It rang somewhere, so it counts as a call of that day.
            $table->boolean('rang')->default(false);
            // The buyer is forgotten, and this call follows as soon as nobody needs it.
            $table->boolean('buyer_gone')->default(false);
            $table->string('note', 300)->nullable();
            // Somebody looked after a call that nobody took.
            $table->timestampTz('seen_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('ended_at')->nullable();
            $table->timestampTz('ask_at')->nullable();
            $table->unique(['shop_id', 'id']);
            $table->foreign(['shop_id', 'order_id'])->references(['shop_id', 'id'])->on('orders')->noActionOnDelete();
            $table->index(['shop_id', 'phone', 'id']);
        });

        // What was said, for the owner and managers. The file itself stands in a store without an address on the web.
        Schema::create('call_sounds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('call_id');
            // What the company calls it. With this we get it from them.
            $table->string('ref', 500);
            $table->string('name', 50)->nullable();
            $table->smallInteger('tries')->default(0);
            // Empty when it is here, or when we gave up.
            $table->timestampTz('next_ask_at')->nullable()->useCurrent();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['shop_id', 'call_id']);
            $table->foreign(['shop_id', 'call_id'])->references(['shop_id', 'id'])->on('calls')->cascadeOnDelete();
        });
        // Calls that were forgotten with their buyer. If the company tells of one again, it is not written again.
        Schema::create('gone_calls', function (Blueprint $table) {
            $table->uuid('key')->primary();
            $table->timestampTz('gone_at')->useCurrent();
        });
        // Files whose row is gone. They are deleted after it.
        Schema::create('lost_sounds', fn (Blueprint $table) => $table->string('name', 50)->primary());

        DB::unprepared(<<<'SQL'
            ALTER TABLE use_prices DROP CONSTRAINT prices_known;
            ALTER TABLE use_prices ADD CONSTRAINT prices_known CHECK (what IN ('sms','wish','start','call') AND price >= 0);
            INSERT INTO use_prices (what, from_day, price) VALUES ('call', '2026-01-01', 100);

            ALTER TABLE call_lines ADD CONSTRAINT lines_number CHECK (number ~ '^\+880[2-9][0-9]{7,9}$'); -- of an office, never of a person
            ALTER TABLE call_lines ADD CONSTRAINT lines_ring CHECK (jsonb_typeof(ring) = 'array' AND jsonb_array_length(ring) <= 3);

            ALTER TABLE calls DROP CONSTRAINT calls_shop_id_order_id_foreign;
            ALTER TABLE calls ADD CONSTRAINT calls_order FOREIGN KEY (shop_id, order_id) REFERENCES orders (shop_id, id) ON DELETE SET NULL (order_id);
            ALTER TABLE calls ADD CONSTRAINT calls_way CHECK (way IN ('in','out') AND (way = 'in' OR (phone IS NOT NULL AND user_id IS NOT NULL OR state NOT IN ('starting','ringing','talking'))));
            -- unsure = the company never told how it ended.
            ALTER TABLE calls ADD CONSTRAINT calls_state CHECK (state IN ('starting','ringing','talking','done','missed','failed','unsure'));
            ALTER TABLE calls ADD CONSTRAINT calls_ended CHECK ((ended_at IS NULL) = (state IN ('starting','ringing','talking')));
            ALTER TABLE calls ADD CONSTRAINT calls_length CHECK (seconds >= 0 AND minutes BETWEEN 0 AND 60);
            CREATE INDEX calls_order ON calls (shop_id, order_id) WHERE order_id IS NOT NULL;
            CREATE INDEX calls_missed ON calls (shop_id, id) WHERE way = 'in' AND state = 'missed' AND seen_at IS NULL;
            CREATE INDEX calls_follow ON calls (shop_id) WHERE buyer_gone;
            CREATE INDEX calls_day ON calls (shop_id, created_at) WHERE way = 'out';
            CREATE INDEX calls_open ON calls (ask_at) WHERE ended_at IS NULL;
            -- A person has one telephone at the ear.
            CREATE UNIQUE INDEX calls_one_at_a_time ON calls (user_id) WHERE ended_at IS NULL AND way = 'out';

            ALTER TABLE call_lines ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON call_lines USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            ALTER TABLE calls ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON calls USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            GRANT SELECT ON call_lines TO poshora_app;
            GRANT SELECT, INSERT ON calls TO poshora_app;
            GRANT UPDATE (ring, record, updated_at) ON call_lines TO poshora_app;
            -- How a call goes on and what it costs is changed by the functions below.
            GRANT UPDATE (order_id, user_id, note, seen_at, ask_at) ON calls TO poshora_app;
            GRANT USAGE ON SEQUENCE calls_id_seq TO poshora_app;

            CREATE INDEX sounds_due ON call_sounds (next_ask_at) WHERE next_ask_at IS NOT NULL;
            ALTER TABLE call_sounds ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON call_sounds USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            GRANT SELECT, INSERT, DELETE, UPDATE (name, tries, next_ask_at) ON call_sounds TO poshora_app;
            GRANT USAGE ON SEQUENCE call_sounds_id_seq TO poshora_app;
            GRANT SELECT, DELETE ON lost_sounds TO poshora_app;
            GRANT SELECT ON gone_calls TO poshora_app;

            CREATE OR REPLACE FUNCTION lose_sound() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF OLD.name IS NOT NULL THEN
                        INSERT INTO public.lost_sounds (name) VALUES (OLD.name) ON CONFLICT DO NOTHING;
                    END IF;
                    UPDATE public.calls c SET sound_gone = true WHERE c.shop_id = OLD.shop_id AND c.id = OLD.call_id;
                    RETURN NULL;
                END $$;
            CREATE TRIGGER lose AFTER DELETE ON call_sounds FOR EACH ROW EXECUTE FUNCTION lose_sound();

            -- Recordings that we have not got yet. Each is given out once in ten minutes, later less often.
            CREATE OR REPLACE FUNCTION sounds_to_take() RETURNS TABLE (shop_id bigint, id bigint)
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ UPDATE public.call_sounds c SET next_ask_at = now() + interval '10 minutes' * greatest(1, c.tries * c.tries)
                       WHERE c.id IN (SELECT x.id FROM public.call_sounds x WHERE x.next_ask_at <= now() ORDER BY x.next_ask_at LIMIT 100 FOR UPDATE SKIP LOCKED) RETURNING c.shop_id, c.id $$;

            -- A new call has happened to nobody yet.
            CREATE OR REPLACE FUNCTION start_call() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    NEW.state := 'starting'; NEW.minutes := 0; NEW.held_move := NULL; NEW.seconds := 0; NEW.ended_at := NULL; NEW.sound_gone := false; NEW.rang := false; NEW.buyer_gone := false; NEW.created_at := clock_timestamp();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER start BEFORE INSERT ON calls FOR EACH ROW EXECUTE FUNCTION start_call();

            -- Holds the price of the longest length. With little money the call is shorter. Gives back how many minutes it may last.
            CREATE OR REPLACE FUNCTION hold_call(which bigint, most integer) RETURNS integer
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE c public.calls; each integer := public.use_price('call'); many integer := least(greatest(most, 0), 60); move bigint;
                BEGIN
                    SELECT * INTO c FROM public.calls x WHERE x.id = which AND x.shop_id = public.current_shop() FOR UPDATE;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'No such call in this shop' USING ERRCODE = 'PS404';
                    END IF;
                    -- News may overtake the question, so it can be ringing already.
                    IF c.ended_at IS NOT NULL OR c.minutes > 0 THEN
                        RAISE EXCEPTION 'The call is on its way already' USING ERRCODE = 'PS006';
                    END IF;
                    IF each > 0 THEN
                        PERFORM FROM public.wallets w WHERE w.shop_id = c.shop_id FOR UPDATE;
                        many := least(many, public.wallet_left() / each);
                        -- A stranger who only lets it ring does not get all of the money. The rest is for the next caller and for SMS.
                        IF c.way = 'in' AND many > 0 THEN
                            many := least(many, greatest(1, public.wallet_left() / each / 2));
                        END IF;
                        IF many < 1 THEN
                            RAISE EXCEPTION 'There is not enough money for it' USING ERRCODE = 'PS013';
                        END IF;
                        PERFORM public.move_money(c.shop_id, 'held', -(many::bigint * each), 'call', many, each);
                        SELECT max(m.id) INTO move FROM public.wallet_moves m WHERE m.shop_id = c.shop_id AND m.kind = 'held' AND m.what = 'call';
                    END IF;
                    UPDATE public.calls x SET minutes = many, held_move = move WHERE x.id = c.id;
                    RETURN many;
                END $$;

            -- A call only goes forward. What was held and not talked comes back, once. True when this news changed something.
            CREATE OR REPLACE FUNCTION move_call(which bigint, next text, talked integer DEFAULT 0) RETURNS boolean
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE c public.calls; h public.wallet_moves; used integer; steps text[] := ARRAY['starting','ringing','talking'];
                BEGIN
                    SELECT * INTO c FROM public.calls x WHERE x.id = which AND x.shop_id = public.current_shop() FOR UPDATE;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'No such call in this shop' USING ERRCODE = 'PS404';
                    END IF;
                    IF next = ANY (steps) THEN
                        IF c.ended_at IS NOT NULL OR array_position(steps, next) <= array_position(steps, c.state) THEN
                            RETURN false;
                        END IF;
                        UPDATE public.calls x SET state = next, rang = true WHERE x.id = c.id;
                        RETURN true;
                    END IF;
                    -- What we gave up on may still turn out. The money is back by then and stays back.
                    IF c.ended_at IS NOT NULL AND (c.state <> 'unsure' OR next = 'unsure') THEN
                        RETURN false;
                    END IF;
                    UPDATE public.calls x SET state = next, seconds = CASE WHEN next = 'done' THEN least(greatest(talked, 0), 86400) ELSE 0 END, ended_at = coalesce(c.ended_at, clock_timestamp()), ask_at = NULL WHERE x.id = c.id;
                    SELECT * INTO h FROM public.wallet_moves m WHERE m.id = c.held_move;
                    IF FOUND AND NOT EXISTS (SELECT FROM public.wallet_moves m WHERE m.of_move = h.id) THEN
                        used := CASE WHEN next = 'done' THEN least(h.units, ceil(greatest(talked, 1) / 60.0)::integer) ELSE 0 END;
                        IF h.units > used AND c.ended_at IS NULL THEN
                            PERFORM public.move_money(c.shop_id, 'back', (h.units - used)::bigint * h.price, 'call', h.units - used, h.price, taken => h.id);
                        END IF;
                    END IF;
                    RETURN true;
                END $$;

            -- To which shop a number belongs. Only the door of the company asks this.
            CREATE OR REPLACE FUNCTION shop_of_line(which text) RETURNS bigint
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT l.shop_id FROM public.call_lines l WHERE l.number = which $$;
            CREATE OR REPLACE FUNCTION shop_of_call(which uuid) RETURNS bigint
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT c.shop_id FROM public.calls c WHERE c.key = which $$;

            -- Calls whose end was not told in time. Each is given out once in ten minutes.
            CREATE OR REPLACE FUNCTION calls_to_ask() RETURNS TABLE (shop_id bigint, id bigint)
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ UPDATE public.calls c SET ask_at = now() + interval '10 minutes'
                       WHERE c.id IN (SELECT x.id FROM public.calls x WHERE x.ended_at IS NULL AND x.ask_at <= now() ORDER BY x.ask_at LIMIT 200 FOR UPDATE SKIP LOCKED) RETURNING c.shop_id, c.id $$;

            -- When a buyer is forgotten, the calls go too. A number that somebody else in the shop still has stays.
            -- One that is going on, or that waits to be called back, goes in the night after that is over.
            CREATE OR REPLACE FUNCTION forget_calls_of(home bigint, numbers text[]) RETURNS void
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ WITH free AS (SELECT c.id, c.ended_at IS NULL OR (c.way = 'in' AND c.state = 'missed' AND c.seen_at IS NULL AND c.created_at > now() - interval '30 days') AS needed
                         FROM public.calls c WHERE c.shop_id = home AND c.phone = ANY (numbers)
                         AND NOT EXISTS (SELECT FROM public.orders o WHERE o.shop_id = home AND o.phone = c.phone)
                         AND NOT EXISTS (SELECT FROM public.orders o WHERE o.shop_id = home AND o.phone2 = c.phone)
                         AND NOT EXISTS (SELECT FROM public.customers k WHERE k.shop_id = home AND k.phone = c.phone)),
                      later AS (UPDATE public.calls c SET buyer_gone = true FROM free f WHERE f.needed AND c.id = f.id),
                      gone AS (DELETE FROM public.calls c USING free f WHERE NOT f.needed AND c.id = f.id RETURNING c.key)
                      INSERT INTO public.gone_calls (key) SELECT g.key FROM gone g ON CONFLICT DO NOTHING $$;

            -- A number that exists in no telephone network, to try calls with. Real ones come from calls:line.
            CREATE OR REPLACE FUNCTION practice_line(seat bigint) RETURNS void
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ INSERT INTO public.call_lines (shop_id, number, ring) VALUES (public.current_shop(), '+8809000' || lpad((public.current_shop() % 1000000)::text, 6, '0'), jsonb_build_array(seat)) ON CONFLICT DO NOTHING $$;

            -- Who called whom is not kept for ever, and what they said much shorter.
            CREATE OR REPLACE FUNCTION forget_old_calls() RETURNS void
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT public.forget_calls_of(c.shop_id, array_agg(DISTINCT c.phone)::text[]) FROM public.calls c WHERE c.buyer_gone GROUP BY c.shop_id;
                      DELETE FROM public.gone_calls WHERE gone_at < now() - interval '90 days';
                      DELETE FROM public.call_sounds s USING public.calls c WHERE c.shop_id = s.shop_id AND c.id = s.call_id AND c.created_at < now() - interval '90 days';
                      DELETE FROM public.calls WHERE ended_at < now() - interval '400 days' $$;

            REVOKE ALL ON FUNCTION lose_sound(), sounds_to_take(), start_call(), hold_call(bigint, integer), move_call(bigint, text, integer), shop_of_line(text), shop_of_call(uuid), calls_to_ask(), forget_old_calls(), forget_calls_of(bigint, text[]), practice_line(bigint) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION lose_sound(), sounds_to_take(), start_call(), hold_call(bigint, integer), move_call(bigint, text, integer), shop_of_line(text), shop_of_call(uuid), calls_to_ask(), forget_old_calls(), practice_line(bigint) TO poshora_app;
            SQL);
        ChangeFunction::texts('drop_binned(text, bigint)', self::DROP);
    }

    public function down(): void
    {
        if (DB::table('calls')->exists() || DB::table('call_lines')->exists() || DB::table('call_sounds')->exists() || DB::table('lost_sounds')->exists()) {
            throw new RuntimeException('Shops have numbers or calls that the older version does not know.');
        }
        ChangeFunction::texts('drop_binned(text, bigint)', array_map(array_reverse(...), self::DROP));
        DB::unprepared(<<<'SQL'
            DROP TABLE call_sounds, lost_sounds, gone_calls, calls, call_lines;
            DROP FUNCTION lose_sound(), sounds_to_take(), start_call(), hold_call(bigint, integer), move_call(bigint, text, integer), shop_of_line(text), shop_of_call(uuid), calls_to_ask(), forget_old_calls(), forget_calls_of(bigint, text[]), practice_line(bigint);
            DELETE FROM use_prices WHERE what = 'call';
            ALTER TABLE use_prices DROP CONSTRAINT prices_known;
            ALTER TABLE use_prices ADD CONSTRAINT prices_known CHECK (what IN ('sms','wish','start') AND price >= 0);
            SQL);
    }
};
