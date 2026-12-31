<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** What a shop pays us: plans that differ in orders a month, bills, and how long a shop is paid for. */
return new class extends Migration
{
    private const TABLES = ['bills', 'shop_plans', 'plan_warnings'];

    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->string('code', 12)->primary();
            // Poisha for a month.
            $table->bigInteger('price');
            // Empty: no end.
            $table->integer('orders')->nullable();
            $table->smallInteger('sort');
        });
        DB::table('plans')->insert([
            ['code' => 'start', 'price' => 0, 'orders' => 30, 'sort' => 1],
            ['code' => 'khata', 'price' => 49900, 'orders' => 300, 'sort' => 2],
            ['code' => 'karbar', 'price' => 99900, 'orders' => 1500, 'sort' => 3],
            ['code' => 'boro', 'price' => 249900, 'orders' => null, 'sort' => 4],
        ]);

        // No line, or a day that is over: the free plan.
        Schema::create('shop_plans', function (Blueprint $table) {
            $table->foreignId('shop_id')->primary()->constrained()->cascadeOnDelete();
            $table->string('plan', 12);
            $table->date('until_day');
            $table->timestampTz('since')->useCurrent();
            $table->foreign('plan')->references('code')->on('plans');
        });

        Schema::create('bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->uuid('once_key');
            $table->string('plan', 12);
            $table->smallInteger('months');
            $table->bigInteger('price')->default(0);
            $table->bigInteger('amount')->default(0);
            // Stays 0 until it is settled how our bills are taxed.
            $table->bigInteger('vat')->default(0);
            $table->string('state', 8)->default('open');
            // Everything below is written when the money is here. Only then a bill gets a number, so no number is missing.
            $table->string('number', 20)->nullable()->unique();
            $table->string('to_name', 80)->nullable();
            // What was left of the plan before, turned into days of this one.
            $table->bigInteger('carried')->default(0);
            $table->date('from_day')->nullable();
            $table->date('until_day')->nullable();
            // Another plan took over what was left of it.
            $table->date('ended_on')->nullable();
            $table->unsignedBigInteger('try_id')->nullable()->unique();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestampTz('paid_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign('plan')->references('code')->on('plans');
            $table->unique(['shop_id', 'id']);
            $table->unique(['shop_id', 'once_key']);
        });

        Schema::create('bill_numbers', function (Blueprint $table) {
            $table->smallInteger('year')->primary();
            $table->integer('last');
        });

        // Each warning goes out once.
        Schema::create('plan_warnings', function (Blueprint $table) {
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 8);
            $table->string('about', 24);
            $table->timestampTz('created_at')->useCurrent();
            $table->primary(['shop_id', 'kind', 'about']);
        });

        Schema::table('pay_tries', function (Blueprint $table) {
            $table->unsignedBigInteger('order_id')->nullable()->change();
            // Bills are paid into our own account, whose keys stand in the settings of the server.
            $table->unsignedBigInteger('account_id')->nullable()->change();
            $table->unsignedBigInteger('bill_id')->nullable();
            $table->foreign(['shop_id', 'bill_id'])->references(['shop_id', 'id'])->on('bills')->noActionOnDelete();
        });

        Schema::table('orders', function (Blueprint $table) {
            // Cancelled and opened again: it takes a place in the plan from that moment on, not from the day it was made.
            $table->timestampTz('counts_from')->nullable();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE pay_tries ADD CONSTRAINT tries_for_one_thing CHECK (num_nonnulls(order_id, bill_id) = 1 AND (bill_id IS NULL) = (account_id IS NOT NULL));
            CREATE UNIQUE INDEX tries_one_open_bill ON pay_tries (shop_id) WHERE bill_id IS NOT NULL AND state IN ('paying','unsure');
            CREATE INDEX tries_of_bill ON pay_tries (shop_id, bill_id) WHERE bill_id IS NOT NULL;
            ALTER TABLE bills ADD CONSTRAINT bills_paid CHECK (state IN ('open','paid') AND (state = 'paid') = (num_nonnulls(number, to_name, from_day, until_day, try_id, paid_at) = 6));
            ALTER TABLE bills ADD CONSTRAINT bills_sums CHECK (months IN (1, 3, 6, 12) AND amount = price * months AND price > 0 AND vat >= 0 AND carried >= 0 AND until_day >= from_day);
            ALTER TABLE plan_warnings ADD CONSTRAINT warnings_kind CHECK (kind IN ('ending','over','crossed','under','stopped'));
            CREATE INDEX orders_opened_again ON orders (shop_id, counts_from) WHERE counts_from IS NOT NULL;
            CREATE INDEX orders_of_month ON orders (shop_id, created_at, id) INCLUDE (state, binned_at, counts_from);

            CREATE OR REPLACE FUNCTION count_order_again() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    NEW.counts_from := clock_timestamp();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER counts_again BEFORE UPDATE ON orders FOR EACH ROW WHEN (OLD.state = 'cancelled' AND NEW.state <> 'cancelled') EXECUTE FUNCTION count_order_again();

            -- The price comes from the table of plans, whatever the page says.
            CREATE OR REPLACE FUNCTION start_bill() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    SELECT p.price INTO STRICT NEW.price FROM public.plans p WHERE p.code = NEW.plan;
                    NEW.amount := NEW.price * NEW.months;
                    NEW.vat := 0; NEW.carried := 0; NEW.state := 'open'; NEW.ended_on := NULL;
                    -- Only a payment gives these. A number that somebody took beforehand would stop the next shop that pays.
                    NEW.number := NULL; NEW.to_name := NULL; NEW.from_day := NULL; NEW.until_day := NULL; NEW.try_id := NULL; NEW.paid_at := NULL;
                    NEW.user_id := public.current_person();
                    NEW.created_at := clock_timestamp();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER start BEFORE INSERT ON bills FOR EACH ROW EXECUTE FUNCTION start_bill();

            -- From when to when a plan would run if it were paid now. The same plan goes on where it ends.
            -- Another one begins today, and what is left of the money paid before becomes days of it.
            CREATE OR REPLACE FUNCTION plan_terms(which text, how_many integer, OUT from_day date, OUT until_day date, OUT carried bigint, OUT changes boolean)
                LANGUAGE plpgsql STABLE SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE today date := (now() AT TIME ZONE 'Asia/Dhaka')::date; s public.shop_plans;
                BEGIN
                    SELECT * INTO s FROM public.shop_plans x WHERE x.shop_id = public.current_shop() AND x.until_day >= today;
                    changes := s.plan IS DISTINCT FROM which;
                    from_day := CASE WHEN changes THEN today ELSE s.until_day + 1 END;
                    carried := 0;
                    IF changes THEN
                        SELECT coalesce(sum(((b.amount + b.carried) * (b.until_day - greatest(b.from_day, today) + 1)) / (b.until_day - b.from_day + 1)), 0) INTO carried
                          FROM public.bills b WHERE b.shop_id = public.current_shop() AND b.state = 'paid' AND b.ended_on IS NULL AND b.until_day >= today;
                    END IF;
                    -- From 31 January a month ends on 28 February and not a day before it. Month by month nobody gets less than for a year at once.
                    until_day := (from_day + make_interval(months => how_many))::date;
                    until_day := until_day - CASE WHEN extract(day FROM until_day) = extract(day FROM from_day) THEN 1 ELSE 0 END
                               + coalesce((SELECT (carried * 30 / nullif(p.price, 0))::integer FROM public.plans p WHERE p.code = which), 0);
                END $$;

            -- The only way to a paid bill and to paid days: a payment of exactly this sum.
            CREATE OR REPLACE FUNCTION settle_bill(which bigint) RETURNS bigint
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE t public.pay_tries; b public.bills; terms record; today date := (now() AT TIME ZONE 'Asia/Dhaka')::date; n integer;
                BEGIN
                    -- One at a time for each shop.
                    PERFORM 1 FROM public.shops s WHERE s.id = public.current_shop() FOR NO KEY UPDATE;
                    SELECT * INTO t FROM public.pay_tries x WHERE x.id = which AND x.shop_id = public.current_shop() AND x.bill_id IS NOT NULL FOR UPDATE;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'No such payment in this shop' USING ERRCODE = 'PS404';
                    END IF;
                    IF t.placed_at IS NOT NULL THEN
                        RETURN t.bill_id;
                    END IF;
                    SELECT * INTO b FROM public.bills x WHERE x.id = t.bill_id FOR UPDATE;
                    IF t.state <> 'paid' OR b.state <> 'open' OR t.amount <> b.amount + b.vat THEN
                        RAISE EXCEPTION 'This payment does not pay the bill' USING ERRCODE = 'PS009';
                    END IF;

                    SELECT * INTO terms FROM public.plan_terms(b.plan, b.months);
                    IF terms.changes THEN
                        UPDATE public.bills x SET ended_on = today WHERE x.shop_id = b.shop_id AND x.state = 'paid' AND x.ended_on IS NULL AND x.until_day >= today;
                    END IF;
                    INSERT INTO public.bill_numbers AS c (year, last) VALUES (extract(year FROM today)::smallint, 1)
                        ON CONFLICT (year) DO UPDATE SET last = c.last + 1 RETURNING c.last INTO n;
                    UPDATE public.bills x SET state = 'paid', number = 'P-' || extract(year FROM today)::integer || '-' || lpad(n::text, greatest(5, length(n::text)), '0'),
                           to_name = (SELECT s.name FROM public.shops s WHERE s.id = b.shop_id), carried = terms.carried,
                           from_day = terms.from_day, until_day = terms.until_day, try_id = t.id, paid_at = t.paid_at
                     WHERE x.id = b.id;
                    INSERT INTO public.shop_plans AS p (shop_id, plan, until_day) VALUES (b.shop_id, b.plan, terms.until_day)
                        ON CONFLICT (shop_id) DO UPDATE SET plan = excluded.plan, until_day = excluded.until_day, since = CASE WHEN terms.changes THEN now() ELSE p.since END;
                    UPDATE public.pay_tries x SET placed_at = now() WHERE x.id = t.id;
                    RETURN b.id;
                END $$;

            -- The plan that counts at this moment, the orders of this month, and since when there are too many of them.
            CREATE OR REPLACE FUNCTION plan_use(at timestamptz) RETURNS TABLE (plan varchar, most integer, until_day date, used bigint, over_at timestamptz)
                LANGUAGE sql STABLE SET search_path = pg_catalog, public, pg_temp
                AS $$ WITH m AS (SELECT date_trunc('month', at AT TIME ZONE 'Asia/Dhaka') AT TIME ZONE 'Asia/Dhaka' AS start),
                           s AS (SELECT x.*, x.until_day >= (at AT TIME ZONE 'Asia/Dhaka')::date AS runs FROM public.shop_plans x WHERE x.shop_id = public.current_shop()),
                           p AS (SELECT * FROM public.plans l WHERE l.code = coalesce((SELECT s.plan FROM s WHERE s.runs), 'start'))
                      SELECT p.code, p.orders, (SELECT s.until_day FROM s),
                             (SELECT count(*) FROM public.orders o, m WHERE o.shop_id = public.current_shop() AND (o.created_at >= m.start OR o.counts_from >= m.start) AND o.state <> 'cancelled' AND o.binned_at IS NULL),
                             (SELECT greatest(
                                  -- Told once is told: the week does not begin again when orders are cancelled and opened anew.
                                  -- Who was really back under the number when we looked gets one more week, once in a month, from the second time we told.
                                  least(n.began, (SELECT min(w.created_at) FROM public.plan_warnings w WHERE w.shop_id = public.current_shop() AND w.kind IN ('over','crossed')
                                      AND w.about = to_char(at AT TIME ZONE 'Asia/Dhaka', 'YYYY-MM ') || p.code || CASE WHEN EXISTS (
                                          SELECT FROM public.plan_warnings u WHERE u.shop_id = w.shop_id AND u.kind = 'under' AND u.about = to_char(at AT TIME ZONE 'Asia/Dhaka', 'YYYY-MM ') || p.code) THEN ' 2' ELSE '' END)),
                                  (SELECT CASE WHEN s.runs THEN s.since ELSE (s.until_day + 1)::timestamp AT TIME ZONE 'Asia/Dhaka' END FROM s))
                                FROM (SELECT coalesce(o.counts_from, o.created_at) AS began FROM public.orders o, m
                                       WHERE p.orders IS NOT NULL AND o.shop_id = public.current_shop() AND (o.created_at >= m.start OR o.counts_from >= m.start) AND o.state <> 'cancelled' AND o.binned_at IS NULL
                                       ORDER BY 1, o.id OFFSET coalesce(p.orders, 0) LIMIT 1) n)
                        FROM p $$;

            -- No shop is chosen yet when the clock asks whom to look at.
            CREATE OR REPLACE FUNCTION shops_to_warn() RETURNS SETOF bigint
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT p.shop_id FROM public.shop_plans p WHERE p.until_day BETWEEN (now() AT TIME ZONE 'Asia/Dhaka')::date AND (now() AT TIME ZONE 'Asia/Dhaka')::date + 5
                      UNION
                      SELECT o.shop_id FROM public.orders o
                       WHERE (o.created_at >= date_trunc('month', now() AT TIME ZONE 'Asia/Dhaka') AT TIME ZONE 'Asia/Dhaka'
                              OR o.counts_from >= date_trunc('month', now() AT TIME ZONE 'Asia/Dhaka') AT TIME ZONE 'Asia/Dhaka') AND o.state <> 'cancelled' AND o.binned_at IS NULL
                       GROUP BY o.shop_id HAVING count(*) > (SELECT min(l.orders) FROM public.plans l)
                      UNION
                      -- Told in this month. Perhaps it is under its number again.
                      SELECT w.shop_id FROM public.plan_warnings w WHERE w.kind IN ('over','crossed') AND w.about LIKE to_char(now() AT TIME ZONE 'Asia/Dhaka', 'YYYY-MM ') || '%' $$;

            -- We look once a day. Who cancels before that and opens again after it would never be seen over the number,
            -- so this moment is written down when it happens. New orders need nothing: each keeps its own time.
            CREATE OR REPLACE FUNCTION note_crossing() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE u record; month text;
                BEGIN
                    -- Two at once would each see the other one still cancelled.
                    PERFORM pg_advisory_xact_lock(hashtextextended('crossing ' || NEW.shop_id, 0));
                    SELECT * INTO u FROM public.plan_use(clock_timestamp());
                    IF u.over_at IS NOT NULL THEN
                        month := to_char(clock_timestamp() AT TIME ZONE 'Asia/Dhaka', 'YYYY-MM ') || u.plan;
                        INSERT INTO public.plan_warnings (shop_id, kind, about, created_at)
                            SELECT NEW.shop_id, 'crossed', month || CASE WHEN EXISTS (SELECT FROM public.plan_warnings w WHERE w.shop_id = NEW.shop_id AND w.kind = 'under' AND w.about = month) THEN ' 2' ELSE '' END, clock_timestamp()
                            ON CONFLICT DO NOTHING;
                    END IF;
                    RETURN NULL;
                END $$;
            CREATE TRIGGER crossing AFTER UPDATE ON orders FOR EACH ROW WHEN (OLD.state = 'cancelled' AND NEW.state <> 'cancelled') EXECUTE FUNCTION note_crossing();

            REVOKE ALL ON FUNCTION start_bill(), count_order_again(), note_crossing(), plan_terms(text, integer), settle_bill(bigint), plan_use(timestamptz), shops_to_warn() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION plan_terms(text, integer), settle_bill(bigint), plan_use(timestamptz), shops_to_warn() TO poshora_app;
            GRANT SELECT ON plans, shop_plans, bills TO poshora_app;
            GRANT INSERT ON bills TO poshora_app;
            GRANT SELECT, INSERT ON plan_warnings TO poshora_app;
            GRANT USAGE ON SEQUENCE bills_id_seq TO poshora_app;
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
        if (DB::table('bills')->exists() || DB::table('shop_plans')->exists()) {
            throw new RuntimeException('There are bills or paid plans that the older version does not know.');
        }

        DB::unprepared('
            DROP TRIGGER crossing ON orders;
            DROP TRIGGER counts_again ON orders;
            DROP FUNCTION count_order_again(), note_crossing();
            DROP INDEX orders_of_month;
            DROP INDEX tries_one_open_bill;
            DROP INDEX tries_of_bill;
            ALTER TABLE pay_tries DROP CONSTRAINT tries_for_one_thing;
            DROP FUNCTION plan_use(timestamptz), shops_to_warn(), settle_bill(bigint), plan_terms(text, integer);
        ');
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('counts_from'));
        Schema::table('pay_tries', function (Blueprint $table) {
            $table->dropForeign(['shop_id', 'bill_id']);
            $table->dropColumn('bill_id');
            $table->unsignedBigInteger('order_id')->nullable(false)->change();
            $table->unsignedBigInteger('account_id')->nullable(false)->change();
        });
        foreach (['plan_warnings', 'bill_numbers', 'bills', 'shop_plans', 'plans'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::unprepared('DROP FUNCTION start_bill();');
    }
};
