<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Taking all data along, and closing a shop for good. */
return new class extends Migration
{
    private const STAYS = 'WHERE s.id = OLD.shop_id)';

    private const STAYS_UNTIL = "WHERE s.id = OLD.shop_id AND s.closed_at > now() - interval '30 days' IS NOT FALSE)";

    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->timestampTz('closed_at')->nullable();
            // Everything is gone. The row stays for its bills, and so that nobody else gets the address.
            $table->timestampTz('forgotten_at')->nullable();
        });

        Schema::create('exports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('state', 8)->default('waiting');
            // The name of the file while it is there.
            $table->string('name', 40)->nullable();
            $table->bigInteger('size')->nullable();
            // Pictures that did not fit in.
            $table->integer('left_out')->default(0);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('ready_at')->nullable();
            $table->unique(['shop_id', 'id']);
        });

        // Each customer that goes is looked for in the orders. Without this a big shop takes minutes.
        Schema::table('orders', fn (Blueprint $table) => $table->index(['shop_id', 'customer_id'], 'orders_customer'));

        Schema::table('lost_photos', function (Blueprint $table) {
            // One of the pictures that everybody can see, in all its sizes.
            $table->boolean('open')->default(false);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE exports ADD CONSTRAINT exports_state CHECK (state IN ('waiting','making','ready','failed','gone') AND (state = 'ready') = (name IS NOT NULL));
            CREATE UNIQUE INDEX exports_one_at_work ON exports (shop_id) WHERE state IN ('waiting','making');
            ALTER TABLE exports ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON exports USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            GRANT SELECT, INSERT ON exports TO poshora_app;
            GRANT UPDATE (state, name, size, left_out, ready_at) ON exports TO poshora_app;
            GRANT USAGE ON SEQUENCE exports_id_seq TO poshora_app;

            ALTER TABLE plan_warnings DROP CONSTRAINT warnings_kind;
            ALTER TABLE plan_warnings ADD CONSTRAINT warnings_kind CHECK (kind IN ('ending','over','crossed','under','stopped','closing'));

            -- The clock of the thirty days is set here and nowhere else.
            CREATE OR REPLACE FUNCTION close_shop() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF OLD.forgotten_at IS NOT NULL THEN
                        RAISE EXCEPTION 'This shop is gone' USING ERRCODE = 'PS006';
                    END IF;
                    IF NEW.status = 'closed' THEN
                        NEW.closed_at := CASE WHEN OLD.status = 'closed' THEN OLD.closed_at ELSE clock_timestamp() END;
                    ELSE
                        IF OLD.status = 'closed' AND NEW.status <> 'paused' THEN
                            RAISE EXCEPTION 'A closed shop comes back paused' USING ERRCODE = 'PS006';
                        END IF;
                        NEW.closed_at := NULL;
                    END IF;
                    -- Only a closed shop can be forgotten, and that is not for the website to say.
                    IF NEW.forgotten_at IS NOT NULL AND (NEW.status <> 'closed' OR current_user = 'poshora_app') THEN
                        RAISE EXCEPTION 'A shop is not forgotten this way' USING ERRCODE = 'PS006';
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER close BEFORE UPDATE ON shops FOR EACH ROW EXECUTE FUNCTION close_shop();

            -- Files that are older than a day, and work that died with its worker.
            CREATE OR REPLACE FUNCTION forget_exports() RETURNS void
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ UPDATE public.exports SET state = 'gone', name = NULL WHERE state = 'ready' AND ready_at <= now() - interval '24 hours';
                      UPDATE public.exports SET state = 'failed' WHERE state IN ('waiting','making') AND created_at <= now() - interval '6 hours' $$;

            -- Money that is on its way at bKash is waited for, but not for ever.
            CREATE OR REPLACE FUNCTION shops_to_forget() RETURNS SETOF bigint
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT s.id FROM public.shops s WHERE s.status = 'closed' AND s.forgotten_at IS NULL AND s.closed_at <= now() - interval '30 days'
                         AND (s.closed_at <= now() - interval '90 days'
                              OR NOT EXISTS (SELECT 1 FROM public.pay_tries t WHERE t.shop_id = s.id AND t.state IN ('paying','unsure'))
                             AND NOT EXISTS (SELECT 1 FROM public.pay_backs b WHERE b.shop_id = s.id AND b.next_ask_at IS NOT NULL)) $$;

            CREATE OR REPLACE FUNCTION shops_to_remind() RETURNS SETOF bigint
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT s.id FROM public.shops s WHERE s.status = 'closed' AND s.forgotten_at IS NULL
                         AND s.closed_at BETWEEN now() - interval '30 days' AND now() - interval '23 days' $$;

            -- Everything of one shop goes, in one piece. The tables are read from the catalogue, so one that is added
            -- later is not forgotten here. What still holds on to another row waits for the next round.
            CREATE OR REPLACE FUNCTION forget_shop(which bigint) RETURNS boolean
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE every text[]; todo text[]; later text[]; one text; keep text;
                BEGIN
                    PERFORM 1 FROM public.shops s WHERE s.id = which AND s.id IN (SELECT public.shops_to_forget()) FOR UPDATE;
                    IF NOT FOUND THEN
                        RETURN false;
                    END IF;
                    -- Looked at again, now that nobody can bring it back in between.
                    IF NOT EXISTS (SELECT 1 FROM public.shops s WHERE s.id = which AND s.status = 'closed' AND s.closed_at <= now() - interval '30 days') THEN
                        RETURN false;
                    END IF;

                    -- A name is taken from the place where only we write it, never from words that a seller typed.
                    -- And what another shop shows is not touched, whoever says that it is theirs.
                    WITH open_ones AS (
                        SELECT p.shop_id, p.path AS name FROM public.product_photos p
                        UNION ALL SELECT l.shop_id, l.photo FROM public.order_lines l
                        UNION ALL SELECT f.shop_id, f.picture FROM public.shop_fronts f
                        UNION ALL SELECT f.shop_id, jsonb_path_query(f.sections, '$[*].photo.path') #>> '{}' FROM public.shop_fronts f
                        UNION ALL SELECT v.shop_id, jsonb_path_query(v.design, '$.photo.path') #>> '{}' FROM public.design_versions v
                        UNION ALL SELECT v.shop_id, jsonb_path_query(v.design, '$.sections[*].photo.path') #>> '{}' FROM public.design_versions v
                        UNION ALL SELECT t.shop_id, t.photo ->> 'path' FROM public.design_turns t
                        UNION ALL SELECT t.shop_id, jsonb_path_query(t.draft, '$.photo.path') #>> '{}' FROM public.design_turns t
                        UNION ALL SELECT t.shop_id, jsonb_path_query(t.draft, '$.sections[*].photo.path') #>> '{}' FROM public.design_turns t
                    ), going AS (
                        SELECT o.name, true AS open FROM open_ones o WHERE o.shop_id = which
                        EXCEPT SELECT o.name, true FROM open_ones o WHERE o.shop_id <> which
                    )
                    INSERT INTO public.lost_photos (name, open)
                        SELECT x.name, bool_or(x.open) FROM (
                            SELECT g.name, g.open FROM going g
                            UNION ALL SELECT r.name, false FROM public.return_photos r WHERE r.shop_id = which
                            UNION ALL SELECT h.photo, false FROM public.help_messages h WHERE h.shop_id = which
                            UNION ALL SELECT jsonb_array_elements_text(v.photos), false FROM public.reviews v WHERE v.shop_id = which
                        ) x WHERE x.name IS NOT NULL AND length(x.name) <= 40 GROUP BY x.name
                        ON CONFLICT DO NOTHING;

                    SELECT array_agg(c.relname::text ORDER BY c.relname) INTO every FROM pg_class c
                      JOIN pg_attribute a ON a.attrelid = c.oid AND a.attname = 'shop_id' AND NOT a.attisdropped
                     WHERE c.relnamespace = 'public'::regnamespace AND c.relkind IN ('r','p') AND c.relname <> 'bills';

                    -- Twice, because a chat that goes leaves a note behind.
                    FOR turn IN 1..2 LOOP
                        todo := every;
                        WHILE cardinality(todo) > 0 LOOP
                            later := '{}';
                            FOREACH one IN ARRAY todo LOOP
                                -- Our bills and what paid them, and who closed the shop.
                                keep := CASE one WHEN 'pay_tries' THEN ' AND bill_id IS NULL' WHEN 'audit_entries' THEN $k$ AND action <> 'shop.closed'$k$ ELSE '' END;
                                BEGIN
                                    EXECUTE format('DELETE FROM public.%I WHERE shop_id = $1%s', one, keep) USING which;
                                EXCEPTION WHEN foreign_key_violation OR restrict_violation OR SQLSTATE 'PS006' OR SQLSTATE 'PS008' THEN
                                    later := later || one;
                                END;
                            END LOOP;
                            IF cardinality(later) = cardinality(todo) THEN
                                RAISE EXCEPTION 'These tables hold on to each other: %', later;
                            END IF;
                            todo := later;
                        END LOOP;
                    END LOOP;

                    UPDATE public.shops s SET name = '-', menus_off = '[]', forgotten_at = now() WHERE s.id = which;
                    RETURN true;
                END $$;

            REVOKE ALL ON FUNCTION close_shop(), forget_exports(), shops_to_forget(), shops_to_remind(), forget_shop(bigint) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION forget_exports(), shops_to_forget(), shops_to_remind(), forget_shop(bigint) TO poshora_app;
        SQL);
        $this->changePayouts(self::STAYS, self::STAYS_UNTIL);
    }

    public function down(): void
    {
        if (DB::table('shops')->whereNotNull('closed_at')->exists()) {
            throw new RuntimeException('There are closed shops that the older version does not know.');
        }

        $this->changePayouts(self::STAYS_UNTIL, self::STAYS);
        DB::unprepared("
            DROP TRIGGER close ON shops;
            DROP FUNCTION close_shop(), forget_exports(), shops_to_forget(), shops_to_remind(), forget_shop(bigint);
            DELETE FROM plan_warnings WHERE kind = 'closing';
            ALTER TABLE plan_warnings DROP CONSTRAINT warnings_kind;
            ALTER TABLE plan_warnings ADD CONSTRAINT warnings_kind CHECK (kind IN ('ending','over','crossed','under','stopped'));
        ");
        Schema::drop('exports');
        Schema::table('orders', fn (Blueprint $table) => $table->dropIndex('orders_customer'));
        Schema::table('lost_photos', fn (Blueprint $table) => $table->dropColumn('open'));
        Schema::table('shops', fn (Blueprint $table) => $table->dropColumn(['closed_at', 'forgotten_at']));
    }

    /** A closed payout stays as long as its shop does. */
    private function changePayouts(string $from, string $to): void
    {
        $now = (string) DB::scalar("select pg_get_functiondef('move_payout'::regproc)");
        if (substr_count($now, $from) !== 1) {
            throw new RuntimeException('The rule for payouts is not the one this step knows.');
        }
        DB::connection()->getPdo()->exec(str_replace($from, $to, $now));
    }
};
