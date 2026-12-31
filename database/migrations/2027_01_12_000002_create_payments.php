<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Money that a buyer pays through a payment company, and money that goes back the same way. */
return new class extends Migration
{
    private const TABLES = ['pay_accounts', 'pay_tries', 'pay_backs'];

    public function up(): void
    {
        Schema::create('pay_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('how', 8);
            // Locked with the key of this installation. Emptied when nothing can be asked or given back any more.
            $table->text('keys')->nullable();
            $table->string('key_end', 4);
            $table->string('state', 8)->default('ready');
            // Another account took its place, or it was taken off. Its payments can still be given back.
            $table->timestampTz('old_at')->nullable();
            $table->timestampsTz();
            $table->unique(['shop_id', 'id']);
        });

        // The company gives two passes an hour and then shuts the door for an hour. Whoever has
        // exactly the same keys shares the pass, also in two shops of one owner.
        Schema::create('pay_passes', function (Blueprint $table) {
            $table->char('door', 64)->primary();
            $table->text('pass')->nullable();
            $table->timestampTz('ends_at')->nullable();
            $table->timestampTz('asked_at')->nullable();
            $table->timestampTz('asked_before')->nullable();
        });

        Schema::create('pay_tries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('account_id');
            // Our own name for this try. The company sends it back, and so does the buyer's browser.
            $table->string('invoice', 40)->unique();
            $table->uuid('once_key');
            $table->bigInteger('amount');
            $table->string('state', 8)->default('made');
            $table->string('payment_id', 80)->nullable()->unique();
            $table->text('link')->nullable();
            $table->string('trx_id', 40)->nullable()->unique();
            $table->bigInteger('credited')->nullable();
            $table->bigInteger('fee')->nullable();
            $table->bigInteger('may_go_back')->nullable();
            // Why it stopped or needs a person, in our own short words.
            $table->string('reason', 12)->nullable();
            $table->timestampTz('tried_at')->nullable();
            $table->timestampTz('paid_at')->nullable();
            // When it was written on the order. Paid and not placed: a person has to decide.
            $table->timestampTz('placed_at')->nullable();
            // Or the owner has settled the rest with the buyer outside, and nobody waits for it.
            $table->timestampTz('settled_at')->nullable();
            $table->timestampTz('next_ask_at')->nullable();
            $table->smallInteger('asked')->default(0);
            $table->timestampTz('created_at')->useCurrent();
            // Only a try that moved no money can go with its order: order_to_bin() keeps all others.
            $table->foreign(['shop_id', 'order_id'])->references(['shop_id', 'id'])->on('orders')->cascadeOnDelete();
            $table->foreign(['shop_id', 'account_id'])->references(['shop_id', 'id'])->on('pay_accounts')->noActionOnDelete();
            $table->unique(['shop_id', 'id']);
            $table->unique(['shop_id', 'once_key']);
            $table->index(['order_id', 'id']);
        });

        Schema::create('pay_backs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('try_id');
            $table->uuid('once_key');
            $table->bigInteger('amount');
            $table->string('state', 8)->default('asking');
            $table->string('trx_id', 40)->nullable()->unique();
            $table->string('reason', 12)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('by_name', 80)->nullable();
            $table->timestampTz('done_at')->nullable();
            $table->timestampTz('next_ask_at')->nullable();
            $table->smallInteger('asked')->default(0);
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign(['shop_id', 'try_id'])->references(['shop_id', 'id'])->on('pay_tries')->noActionOnDelete();
            $table->unique(['shop_id', 'id']);
            $table->unique(['shop_id', 'once_key']);
            $table->index(['try_id', 'id']);
        });

        Schema::table('order_payments', function (Blueprint $table) {
            $table->unsignedBigInteger('try_id')->nullable()->unique();
            $table->unsignedBigInteger('back_id')->nullable()->unique();
            $table->foreign(['shop_id', 'try_id'])->references(['shop_id', 'id'])->on('pay_tries')->noActionOnDelete();
            $table->foreign(['shop_id', 'back_id'])->references(['shop_id', 'id'])->on('pay_backs')->noActionOnDelete();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE pay_accounts ADD CONSTRAINT pay_accounts_words CHECK (how IN ('bkash') AND state IN ('ready','refused') AND (keys IS NOT NULL OR old_at IS NOT NULL));
            CREATE UNIQUE INDEX pay_accounts_one_now ON pay_accounts (shop_id, how) WHERE old_at IS NULL;
            ALTER TABLE pay_tries ADD CONSTRAINT tries_state CHECK (state IN ('made','paying','paid','failed','unsure'));
            ALTER TABLE pay_tries ADD CONSTRAINT tries_numbers CHECK (amount > 0 AND coalesce(credited, 0) >= 0 AND coalesce(fee, 0) >= 0 AND coalesce(may_go_back, 0) BETWEEN 0 AND amount);
            ALTER TABLE pay_tries ADD CONSTRAINT tries_paid CHECK ((state = 'paid') = (paid_at IS NOT NULL) AND (state = 'paid') = (trx_id IS NOT NULL) AND (placed_at IS NULL OR state = 'paid') AND (settled_at IS NULL OR state = 'paid' AND placed_at IS NULL));
            ALTER TABLE pay_tries ADD CONSTRAINT tries_sent CHECK (state IN ('made','failed') OR payment_id IS NOT NULL AND tried_at IS NOT NULL);
            -- While one is being paid, or nobody knows, no second one can take money for the same order.
            CREATE UNIQUE INDEX tries_one_open ON pay_tries (order_id) WHERE state IN ('paying','unsure');
            CREATE INDEX tries_due ON pay_tries (next_ask_at) WHERE next_ask_at IS NOT NULL;
            CREATE INDEX tries_for_a_person ON pay_tries (shop_id) WHERE state = 'paid' AND placed_at IS NULL AND settled_at IS NULL OR state = 'unsure' AND next_ask_at IS NULL;
            ALTER TABLE pay_backs ADD CONSTRAINT backs_state CHECK (state IN ('asking','unsure','done','failed') AND (state = 'done') = (done_at IS NOT NULL) AND (state = 'done') = (trx_id IS NOT NULL));
            ALTER TABLE pay_backs ADD CONSTRAINT backs_amount CHECK (amount > 0);
            CREATE UNIQUE INDEX backs_one_open ON pay_backs (try_id) WHERE state IN ('asking','unsure');
            CREATE INDEX backs_due ON pay_backs (next_ask_at) WHERE next_ask_at IS NOT NULL;
            ALTER TABLE order_payments ADD CONSTRAINT payments_one_source CHECK (num_nonnulls(try_id, back_id) <= 1);

            CREATE OR REPLACE FUNCTION keep_try() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF NEW.state <> OLD.state AND NOT (OLD.state, NEW.state) IN (
                        ('made','paying'), ('made','failed'), ('paying','paid'), ('paying','failed'), ('paying','unsure'), ('unsure','paid'), ('unsure','failed'), ('failed','paid')) THEN
                        RAISE EXCEPTION 'A payment cannot go from % to %', OLD.state, NEW.state USING ERRCODE = 'PS006';
                    END IF;
                    IF (OLD.payment_id IS NOT NULL AND NEW.payment_id IS DISTINCT FROM OLD.payment_id)
                       OR (OLD.trx_id IS NOT NULL AND NEW.trx_id IS DISTINCT FROM OLD.trx_id)
                       OR (OLD.placed_at IS NOT NULL AND NEW.placed_at IS DISTINCT FROM OLD.placed_at)
                       OR (OLD.settled_at IS NOT NULL AND NEW.settled_at IS DISTINCT FROM OLD.settled_at) THEN
                        RAISE EXCEPTION 'What was paid stands still' USING ERRCODE = 'PS006';
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER keep BEFORE UPDATE ON pay_tries FOR EACH ROW EXECUTE FUNCTION keep_try();

            -- A new line is only an open page. That money moved is said later, step by step.
            CREATE OR REPLACE FUNCTION start_try() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF NEW.state <> 'made' OR num_nonnulls(NEW.payment_id, NEW.trx_id, NEW.credited, NEW.fee, NEW.may_go_back, NEW.tried_at, NEW.paid_at, NEW.placed_at, NEW.settled_at) > 0 THEN
                        RAISE EXCEPTION 'A payment begins with an open page' USING ERRCODE = 'PS006';
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER start BEFORE INSERT ON pay_tries FOR EACH ROW EXECUTE FUNCTION start_try();

            -- Never more back than was paid, also when two people press at the same moment.
            CREATE OR REPLACE FUNCTION start_back() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE t public.pay_tries; gone bigint;
                BEGIN
                    SELECT * INTO t FROM public.pay_tries x WHERE x.id = NEW.try_id AND x.shop_id = NEW.shop_id AND x.shop_id = public.current_shop() FOR UPDATE;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'No such payment in this shop' USING ERRCODE = 'PS404';
                    END IF;
                    SELECT coalesce(sum(b.amount), 0) INTO gone FROM public.pay_backs b WHERE b.try_id = t.id AND b.state <> 'failed';
                    IF t.state <> 'paid' OR t.settled_at IS NOT NULL OR NEW.state <> 'asking' OR gone + NEW.amount > coalesce(t.may_go_back, t.amount) THEN
                        RAISE EXCEPTION 'More than can go back' USING ERRCODE = 'PS009';
                    END IF;
                    NEW.user_id := public.current_person();
                    NEW.created_at := clock_timestamp();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER start BEFORE INSERT ON pay_backs FOR EACH ROW EXECUTE FUNCTION start_back();

            CREATE OR REPLACE FUNCTION keep_back() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF NEW.state <> OLD.state AND NOT (OLD.state, NEW.state) IN (('asking','unsure'), ('asking','done'), ('asking','failed'), ('unsure','done'), ('unsure','failed')) THEN
                        RAISE EXCEPTION 'A payment back cannot go from % to %', OLD.state, NEW.state USING ERRCODE = 'PS006';
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER keep BEFORE UPDATE ON pay_backs FOR EACH ROW EXECUTE FUNCTION keep_back();

            -- A line on an order that names a payment says exactly what was paid.
            CREATE OR REPLACE FUNCTION payment_fits() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF NEW.try_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM public.pay_tries t WHERE t.id = NEW.try_id AND t.shop_id = NEW.shop_id AND t.order_id = NEW.order_id AND t.state = 'paid' AND t.settled_at IS NULL AND t.amount = NEW.amount
                           AND NOT EXISTS (SELECT 1 FROM public.pay_backs b WHERE b.try_id = t.id AND b.state <> 'failed'))
                    OR NEW.back_id IS NOT NULL AND NOT EXISTS (
                        SELECT 1 FROM public.pay_backs b JOIN public.pay_tries t ON t.id = b.try_id
                         WHERE b.id = NEW.back_id AND b.shop_id = NEW.shop_id AND t.order_id = NEW.order_id AND b.state = 'done' AND b.amount = -NEW.amount) THEN
                        RAISE EXCEPTION 'The line does not say what was paid' USING ERRCODE = 'PS009';
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER fits BEFORE INSERT ON order_payments FOR EACH ROW EXECUTE FUNCTION payment_fits();

            -- What a rider has to collect is told once. So a parcel waits until it is known what was paid, and until money that goes back has gone.
            CREATE OR REPLACE FUNCTION parcel_waits_for_back() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF (NEW.account_id IS NOT NULL OR EXISTS (SELECT 1 FROM public.orders o WHERE o.id = NEW.order_id AND o.state <> 'sent')) AND (EXISTS (
                        SELECT 1 FROM public.pay_backs b JOIN public.pay_tries t ON t.id = b.try_id
                         WHERE t.order_id = NEW.order_id AND t.placed_at IS NOT NULL AND b.state <> 'failed'
                           AND NOT EXISTS (SELECT 1 FROM public.order_payments p WHERE p.back_id = b.id))
                       OR EXISTS (
                        SELECT 1 FROM public.pay_tries t
                         WHERE t.order_id = NEW.order_id AND (t.state IN ('paying','unsure') OR t.state = 'paid' AND t.placed_at IS NULL AND t.settled_at IS NULL
                           AND t.amount > (SELECT coalesce(sum(b.amount), 0) FROM public.pay_backs b WHERE b.try_id = t.id AND b.state <> 'failed')))) THEN
                        RAISE EXCEPTION 'Money of the buyer is on its way' USING ERRCODE = 'PS008';
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER waits BEFORE INSERT ON parcels FOR EACH ROW EXECUTE FUNCTION parcel_waits_for_back();

            CREATE OR REPLACE FUNCTION order_to_bin() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF EXISTS (SELECT 1 FROM public.order_payments p WHERE p.order_id = NEW.id)
                       OR EXISTS (SELECT 1 FROM public.parcels p WHERE p.order_id = NEW.id)
                       OR EXISTS (SELECT 1 FROM public.pay_tries t WHERE t.order_id = NEW.id AND t.state IN ('paying','unsure','paid')) THEN
                        RAISE EXCEPTION 'An order with money or a parcel stays' USING ERRCODE = 'PS011';
                    END IF;
                    RETURN NEW;
                END $$;

            -- No shop is chosen yet when the clock looks for work. Each one goes to one worker only.
            CREATE OR REPLACE FUNCTION payments_due(most integer) RETURNS TABLE (shop_id bigint, try_id bigint, back_id bigint)
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ WITH a AS (UPDATE public.pay_tries t SET next_ask_at = now() + interval '30 minutes'
                                  WHERE t.id IN (SELECT w.id FROM public.pay_tries w WHERE w.next_ask_at <= now() ORDER BY w.next_ask_at LIMIT most FOR UPDATE SKIP LOCKED)
                                  RETURNING t.shop_id, t.id),
                           b AS (UPDATE public.pay_backs t SET next_ask_at = now() + interval '30 minutes'
                                  WHERE t.id IN (SELECT w.id FROM public.pay_backs w WHERE w.next_ask_at <= now() ORDER BY w.next_ask_at LIMIT most FOR UPDATE SKIP LOCKED)
                                  RETURNING t.shop_id, t.id)
                      SELECT a.shop_id, a.id, NULL::bigint FROM a UNION ALL SELECT b.shop_id, NULL::bigint, b.id FROM b $$;

            -- After 60 days nothing can go back any more, so the keys of an old account have no use.
            CREATE OR REPLACE FUNCTION forget_old_pay_keys() RETURNS void
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ UPDATE public.pay_accounts p SET keys = NULL WHERE p.old_at < now() - interval '61 days' AND p.keys IS NOT NULL;
                      DELETE FROM public.pay_passes x WHERE coalesce(x.asked_at, x.ends_at) < now() - interval '1 day' $$;

            REVOKE ALL ON FUNCTION keep_try(), start_try(), start_back(), keep_back(), payment_fits(), parcel_waits_for_back(), payments_due(integer), forget_old_pay_keys() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION payments_due(integer), forget_old_pay_keys() TO poshora_app;

            GRANT SELECT, INSERT ON pay_accounts, pay_tries, pay_backs TO poshora_app;
            GRANT UPDATE (keys, key_end, state, old_at, updated_at) ON pay_accounts TO poshora_app;
            GRANT UPDATE (state, payment_id, link, trx_id, credited, fee, may_go_back, reason, tried_at, paid_at, placed_at, settled_at, next_ask_at, asked) ON pay_tries TO poshora_app;
            GRANT UPDATE (state, trx_id, reason, done_at, next_ask_at, asked) ON pay_backs TO poshora_app;
            GRANT SELECT, INSERT, UPDATE ON pay_passes TO poshora_app;
            GRANT USAGE ON SEQUENCE pay_accounts_id_seq, pay_tries_id_seq, pay_backs_id_seq TO poshora_app;
        SQL);

        foreach (self::TABLES as $table) {
            DB::unprepared("
                ALTER TABLE $table ENABLE ROW LEVEL SECURITY;
                CREATE POLICY own_shop ON $table USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            ");
        }
    }

    public function down(): void
    {
        if (DB::table('pay_tries')->exists() || DB::table('pay_accounts')->exists()) {
            throw new RuntimeException('There are payments or payment accounts that the older version does not know.');
        }

        DB::unprepared(<<<'SQL'
            DROP TRIGGER fits ON order_payments;
            DROP TRIGGER waits ON parcels;
            CREATE OR REPLACE FUNCTION order_to_bin() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF EXISTS (SELECT 1 FROM public.order_payments p WHERE p.order_id = NEW.id)
                       OR EXISTS (SELECT 1 FROM public.parcels p WHERE p.order_id = NEW.id) THEN
                        RAISE EXCEPTION 'An order with money or a parcel stays' USING ERRCODE = 'PS011';
                    END IF;
                    RETURN NEW;
                END $$;
        SQL);
        Schema::table('order_payments', function (Blueprint $table) {
            $table->dropForeign(['shop_id', 'try_id']);
            $table->dropForeign(['shop_id', 'back_id']);
            $table->dropColumn(['try_id', 'back_id']);
        });
        foreach (['pay_backs', 'pay_tries', 'pay_passes', 'pay_accounts'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::unprepared('DROP FUNCTION keep_try(), start_try(), start_back(), keep_back(), payment_fits(), parcel_waits_for_back(), payments_due(integer), forget_old_pay_keys();');
    }
};
