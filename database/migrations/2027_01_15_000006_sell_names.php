<?php

use App\Support\ChangeFunction;
use App\Support\OlderVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Names of their own that shops buy from us, such as myshop.com. Money comes first and the name
 * second, so the database keeps both together: a paid name is got, or its money is in the balance.
 */
return new class extends Migration
{
    /** @var list<array{string, string}> */
    private const START = [["IF NEW.what = 'balance' THEN", <<<'SQL'
        NEW.name := CASE WHEN NEW.what IN ('name','renew') THEN NEW.name END;
                    IF NEW.what IN ('name','renew') THEN
                        NEW.plan := NULL; NEW.months := 1;
                        SELECT CASE NEW.what WHEN 'name' THEN e.first ELSE e.later END INTO STRICT NEW.price FROM public.name_endings e WHERE e.ending = split_part(NEW.name, '.', 2);
                    ELSIF NEW.what = 'balance' THEN
        SQL]];

    /** @var list<array{string, string}> */
    private const SETTLE = [
        ["IF b.what = 'balance' THEN", "IF b.what <> 'plan' THEN"],
        ["PERFORM public.move_money(b.shop_id, 'paid_in', b.amount, bill => b.id);", "IF b.what = 'balance' THEN PERFORM public.move_money(b.shop_id, 'paid_in', b.amount, bill => b.id); ELSE PERFORM public.name_paid(b.id); END IF;"],
        ['WHERE c.amount = b.amount AND c.bonus > 0;', "WHERE b.what = 'balance' AND c.amount = b.amount AND c.bonus > 0;"],
    ];

    /** @var list<array{string, string}> money for a name has to find its end before the shop is gone */
    private const FORGET = [["AND (s.closed_at <= now() - interval '90 days'", "AND NOT EXISTS (SELECT 1 FROM public.bought_names n WHERE n.shop_id = s.id AND (n.state = 'waiting' OR n.renew_bill_id IS NOT NULL)) AND (s.closed_at <= now() - interval '90 days'"]];

    public function up(): void
    {
        // Poisha for a year, and in US cents the most that we pay for it ourselves. A dearer name is not sold.
        Schema::create('name_endings', function (Blueprint $table) {
            $table->string('ending', 8)->primary();
            $table->integer('first');
            $table->integer('later');
            $table->integer('most_first');
            $table->integer('most_later');
            $table->smallInteger('sort');
        });
        foreach ([['com', 1690, 1690], ['net', 1990, 1990], ['org', 1690, 1990], ['shop', 590, 4990], ['store', 590, 6490], ['xyz', 490, 1990], ['info', 690, 3490]] as $at => [$ending, $first, $later]) {
            DB::table('name_endings')->insert([
                'ending' => $ending, 'first' => $first * 100, 'later' => $later * 100, 'most_first' => intdiv($first * 4, 5), 'most_later' => intdiv($later * 4, 5), 'sort' => $at + 1,
            ]);
        }

        Schema::table('bills', fn (Blueprint $table) => $table->string('name', 64)->nullable());

        Schema::create('bought_names', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 64);
            // asked = not paid, waiting = paid and being bought, ours = the shop has it, no = could not be bought, gone = ended or moved away
            $table->string('state', 8)->default('asked');
            $table->string('why', 12)->nullable();
            // Who the name belongs to. Forgotten as soon as there is no name.
            $table->jsonb('holder');
            $table->unsignedBigInteger('bill_id')->unique();
            // A later year that is paid and not done yet.
            $table->unsignedBigInteger('renew_bill_id')->nullable()->unique();
            $table->date('until_day')->nullable();
            $table->smallInteger('tries')->default(0);
            $table->timestampTz('paid_at')->nullable();
            $table->timestampTz('bought_at')->nullable();
            $table->timestampTz('pointed_at')->nullable();
            $table->timestampTz('next_try_at')->nullable();
            // How many days were left when the owner was told last.
            $table->smallInteger('told')->nullable();
            // When the code for moving was shown last. From then on we look whether the name has left.
            $table->timestampTz('code_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign(['shop_id', 'bill_id'])->references(['shop_id', 'id'])->on('bills')->noActionOnDelete();
            $table->foreign(['shop_id', 'renew_bill_id'])->references(['shop_id', 'id'])->on('bills')->noActionOnDelete();
            $table->index(['shop_id', 'id']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE name_endings ADD CONSTRAINT endings_sums CHECK (least(first, later, most_first, most_later) > 0);
            ALTER TABLE bills DROP CONSTRAINT bills_paid;
            ALTER TABLE bills ADD CONSTRAINT bills_paid CHECK (state IN ('open','paid') AND (what IN ('name','renew')) = (name IS NOT NULL) AND CASE what
                WHEN 'plan' THEN plan IS NOT NULL AND (state = 'paid') = (num_nonnulls(number, to_name, from_day, until_day, try_id, paid_at) = 6)
                WHEN 'balance' THEN plan IS NULL AND num_nonnulls(from_day, until_day, ended_on) = 0 AND carried = 0 AND (state = 'paid') = (num_nonnulls(number, to_name, try_id, paid_at) = 4)
                WHEN 'name' THEN plan IS NULL AND num_nonnulls(from_day, until_day, ended_on) = 0 AND carried = 0 AND (state = 'paid') = (num_nonnulls(number, to_name, try_id, paid_at) = 4)
                WHEN 'renew' THEN plan IS NULL AND num_nonnulls(from_day, until_day, ended_on) = 0 AND carried = 0 AND (state = 'paid') = (num_nonnulls(number, to_name, try_id, paid_at) = 4)
                ELSE false END);
            ALTER TABLE bills ADD CONSTRAINT bills_name CHECK (name ~ '^[a-z0-9]([a-z0-9-]{0,48}[a-z0-9])?\.[a-z]{2,8}$');

            ALTER TABLE bought_names ADD CONSTRAINT names_state CHECK (CASE state
                WHEN 'asked' THEN num_nonnulls(until_day, paid_at, bought_at, renew_bill_id, next_try_at) = 0
                WHEN 'waiting' THEN paid_at IS NOT NULL AND num_nonnulls(until_day, bought_at, renew_bill_id) = 0
                WHEN 'ours' THEN num_nonnulls(paid_at, bought_at, until_day) = 3
                WHEN 'no' THEN why IS NOT NULL AND num_nonnulls(until_day, bought_at, renew_bill_id) = 0
                WHEN 'gone' THEN num_nonnulls(renew_bill_id, next_try_at) = 0
                ELSE false END);
            -- One shop has one name, and one name has one shop.
            CREATE UNIQUE INDEX names_one_shop ON bought_names (name) WHERE state IN ('waiting','ours');
            CREATE UNIQUE INDEX names_one_each ON bought_names (shop_id) WHERE state IN ('waiting','ours');
            CREATE INDEX names_due ON bought_names (next_try_at) WHERE next_try_at IS NOT NULL;

            ALTER TABLE bought_names ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON bought_names USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());

            -- A wish only. What it becomes is decided by the functions below.
            CREATE OR REPLACE FUNCTION start_name() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    SELECT b.name INTO STRICT NEW.name FROM public.bills b WHERE b.id = NEW.bill_id AND b.shop_id = NEW.shop_id AND b.what = 'name' AND b.state = 'open';
                    NEW.state := 'asked'; NEW.why := NULL; NEW.renew_bill_id := NULL; NEW.until_day := NULL; NEW.tries := 0; NEW.told := NULL;
                    NEW.paid_at := NULL; NEW.bought_at := NULL; NEW.pointed_at := NULL; NEW.code_at := NULL; NEW.next_try_at := NULL; NEW.created_at := now();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER start BEFORE INSERT ON bought_names FOR EACH ROW EXECUTE FUNCTION start_name();

            -- Asked before money is taken: is this bill still for something that can be had?
            CREATE OR REPLACE FUNCTION name_can_be_paid(which bigint) RETURNS boolean
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT EXISTS (
                        SELECT FROM public.bills b JOIN public.name_endings e ON e.ending = split_part(b.name, '.', 2)
                         WHERE b.id = which AND b.shop_id = public.current_shop() AND b.state = 'open' AND CASE b.what
                            WHEN 'name' THEN b.price = e.first
                                AND EXISTS (SELECT FROM public.bought_names n WHERE n.bill_id = b.id AND n.state = 'asked')
                                AND NOT EXISTS (SELECT FROM public.bought_names n WHERE n.state IN ('waiting','ours') AND (n.name = b.name OR n.shop_id = b.shop_id))
                            WHEN 'renew' THEN b.price = e.later
                                AND EXISTS (SELECT FROM public.bought_names n WHERE n.shop_id = b.shop_id AND n.name = b.name AND n.state = 'ours' AND n.renew_bill_id IS NULL
                                    AND (now() AT TIME ZONE 'Asia/Dhaka')::date BETWEEN n.until_day - 90 AND n.until_day + 25)
                            ELSE false END) $$;

            -- Only settle_bill calls it. The money is here, so it becomes work to do, or goes to the balance if somebody was faster.
            CREATE OR REPLACE FUNCTION name_paid(which bigint) RETURNS void
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE b public.bills; n public.bought_names;
                BEGIN
                    SELECT * INTO STRICT b FROM public.bills x WHERE x.id = which;
                    PERFORM pg_advisory_xact_lock(hashtextextended('name ' || b.name, 0));
                    SELECT * INTO n FROM public.bought_names x WHERE x.shop_id = b.shop_id AND CASE b.what
                        WHEN 'name' THEN x.bill_id = b.id AND x.state = 'asked'
                        ELSE x.name = b.name AND x.state = 'ours' AND x.renew_bill_id IS NULL END FOR UPDATE;
                    IF n.id IS NOT NULL AND b.what = 'renew' THEN
                        UPDATE public.bought_names x SET renew_bill_id = b.id, why = NULL, tries = 0, paid_at = clock_timestamp(), next_try_at = date_trunc('second', now()) WHERE x.id = n.id;
                    ELSIF n.id IS NOT NULL AND NOT EXISTS (SELECT FROM public.bought_names x WHERE x.state IN ('waiting','ours') AND (x.name = b.name OR x.shop_id = b.shop_id)) THEN
                        UPDATE public.bought_names x SET state = 'waiting', paid_at = clock_timestamp(), next_try_at = date_trunc('second', now()) WHERE x.id = n.id;
                    ELSE
                        -- Still due once, because the owner has to hear of it.
                        UPDATE public.bought_names x SET state = 'no', why = 'taken', holder = '{}', paid_at = clock_timestamp(), next_try_at = date_trunc('second', now()) WHERE x.id = n.id;
                        PERFORM public.move_money(b.shop_id, 'paid_in', b.amount + b.vat, bill => b.id);
                    END IF;
                END $$;

            CREATE OR REPLACE FUNCTION name_got(which bigint, until date) RETURNS void
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    UPDATE public.bought_names n SET state = 'ours', until_day = until, renew_bill_id = NULL, why = NULL, tries = 0, told = NULL,
                           bought_at = coalesce(n.bought_at, clock_timestamp()), next_try_at = CASE WHEN n.pointed_at IS NULL THEN date_trunc('second', now()) END
                     WHERE n.id = which AND n.shop_id = public.current_shop() AND until > coalesce(n.until_day, (now() AT TIME ZONE 'Asia/Dhaka')::date)
                       AND (n.state = 'waiting' OR (n.state = 'ours' AND n.renew_bill_id IS NOT NULL));
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'No such name to be got in this shop' USING ERRCODE = 'PS404';
                    END IF;
                END $$;

            -- It cannot be had, and that is sure. All that was paid for it goes to the balance, once.
            CREATE OR REPLACE FUNCTION name_not_got(which bigint, reason text) RETURNS bigint
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE n public.bought_names; b public.bills;
                BEGIN
                    SELECT * INTO n FROM public.bought_names x WHERE x.id = which AND x.shop_id = public.current_shop()
                       AND (x.state = 'waiting' OR (x.state = 'ours' AND x.renew_bill_id IS NOT NULL)) FOR UPDATE;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'No such name to be given up in this shop' USING ERRCODE = 'PS404';
                    END IF;
                    SELECT * INTO STRICT b FROM public.bills x WHERE x.id = coalesce(n.renew_bill_id, n.bill_id);
                    IF n.state = 'waiting' THEN
                        UPDATE public.bought_names x SET state = 'no', why = reason, holder = '{}', next_try_at = NULL WHERE x.id = n.id;
                    ELSE
                        UPDATE public.bought_names x SET why = reason, renew_bill_id = NULL, tries = 0, next_try_at = CASE WHEN x.pointed_at IS NULL THEN date_trunc('second', now()) END WHERE x.id = n.id;
                    END IF;
                    PERFORM public.move_money(b.shop_id, 'paid_in', b.amount + b.vat, bill => b.id);
                    RETURN b.amount + b.vat;
                END $$;

            CREATE OR REPLACE FUNCTION names_due(most integer) RETURNS TABLE (shop_id bigint, id bigint)
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ UPDATE public.bought_names n SET next_try_at = now() + interval '10 minutes'
                       WHERE n.id IN (SELECT w.id FROM public.bought_names w WHERE w.next_try_at <= now() ORDER BY w.next_try_at LIMIT most FOR UPDATE SKIP LOCKED)
                      RETURNING n.shop_id, n.id $$;

            -- The step that an owner has to hear of next: so many days before the end, or 0 after it. 99 = only look whether it has left.
            CREATE OR REPLACE FUNCTION names_to_tell() RETURNS TABLE (shop_id bigint, id bigint, step integer)
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT n.shop_id, n.id, s.step FROM public.bought_names n JOIN public.shops h ON h.id = n.shop_id AND h.status <> 'closed',
                             LATERAL (SELECT min(x) AS step FROM unnest(ARRAY[0, 1, 5, 14, 30, 45]) x WHERE n.until_day - (now() AT TIME ZONE 'Asia/Dhaka')::date <= x) s
                       WHERE n.state = 'ours' AND n.renew_bill_id IS NULL AND s.step IS NOT NULL AND (n.told IS NULL OR n.told > s.step)
                         AND n.until_day >= (now() AT TIME ZONE 'Asia/Dhaka')::date - 25
                      UNION ALL SELECT n.shop_id, n.id, 99 FROM public.bought_names n WHERE n.state = 'ours' AND n.renew_bill_id IS NULL AND n.code_at > now() - interval '60 days' $$;

            -- Names that ended long ago, wishes that nobody paid, and people whom we need not know any more.
            CREATE OR REPLACE FUNCTION forget_names() RETURNS void
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    UPDATE public.bought_names n SET state = 'gone', why = 'ended', holder = '{}', next_try_at = NULL
                     WHERE n.state = 'ours' AND n.renew_bill_id IS NULL AND n.until_day < (now() AT TIME ZONE 'Asia/Dhaka')::date - 30;
                    DELETE FROM public.bought_names n WHERE (n.state = 'asked' AND n.created_at < now() - interval '30 days'
                        AND NOT EXISTS (SELECT FROM public.pay_tries t WHERE t.bill_id = n.bill_id AND (t.state IN ('paying','unsure') OR (t.state = 'paid' AND t.placed_at IS NULL))))
                        OR (n.state IN ('no','gone') AND n.created_at < now() - interval '400 days');
                END $$;

            -- The owner has taken it to another company.
            CREATE OR REPLACE FUNCTION name_gone(which bigint) RETURNS void
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ UPDATE public.bought_names n SET state = 'gone', why = 'moved', holder = '{}', next_try_at = NULL
                       WHERE n.id = which AND n.shop_id = public.current_shop() AND n.state = 'ours' AND n.renew_bill_id IS NULL $$;

            REVOKE ALL ON FUNCTION start_name(), name_can_be_paid(bigint), name_paid(bigint), name_got(bigint, date), name_not_got(bigint, text), names_due(integer), names_to_tell(), forget_names(), name_gone(bigint) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION name_can_be_paid(bigint), name_got(bigint, date), name_not_got(bigint, text), names_due(integer), names_to_tell(), forget_names(), name_gone(bigint) TO poshora_app;
            GRANT SELECT ON name_endings TO poshora_app;
            GRANT SELECT, INSERT ON bought_names TO poshora_app;
            GRANT UPDATE (tries, pointed_at, next_try_at, told, code_at) ON bought_names TO poshora_app;
            GRANT USAGE ON SEQUENCE bought_names_id_seq TO poshora_app;
        SQL);

        ChangeFunction::texts('start_bill()', self::START);
        ChangeFunction::texts('settle_bill(bigint)', self::SETTLE);
        ChangeFunction::texts('shops_to_forget()', self::FORGET);
    }

    public function down(): void
    {
        OlderVersion::refuseIfSites();
        if (DB::table('bought_names')->whereIn('state', ['waiting', 'ours'])->exists() || DB::table('bills')->whereIn('what', ['name', 'renew'])->where('state', 'paid')->exists()) {
            throw new RuntimeException('Shops have bought names that the older version does not know.');
        }
        $names = DB::table('bills')->whereIn('what', ['name', 'renew'])->select('id');
        if (DB::table('pay_tries')->whereIn('bill_id', $names)->where(fn ($some) => $some->whereIn('state', ['paying', 'unsure'])->orWhere(fn ($one) => $one->where('state', 'paid')->whereNull('placed_at')))->exists()) {
            throw new RuntimeException('A payment for a name is under way at bKash. Wait until it is settled.');
        }

        foreach (['shops_to_forget()' => self::FORGET, 'settle_bill(bigint)' => self::SETTLE, 'start_bill()' => self::START] as $function => $changes) {
            ChangeFunction::texts($function, array_map(fn (array $pair): array => [$pair[1], $pair[0]], $changes));
        }
        Schema::drop('bought_names');
        DB::unprepared("
            DROP FUNCTION start_name(), name_can_be_paid(bigint), name_paid(bigint), name_got(bigint, date), name_not_got(bigint, text), names_due(integer), names_to_tell(), forget_names(), name_gone(bigint);
            DROP TABLE name_endings;
            DELETE FROM pay_tries t USING bills b WHERE b.id = t.bill_id AND b.what IN ('name','renew');
            DELETE FROM bills WHERE what IN ('name','renew');
            ALTER TABLE bills DROP CONSTRAINT bills_name;
            ALTER TABLE bills DROP CONSTRAINT bills_paid;
            ALTER TABLE bills DROP COLUMN name;
            ALTER TABLE bills ADD CONSTRAINT bills_paid CHECK (state IN ('open','paid') AND CASE what
                WHEN 'plan' THEN plan IS NOT NULL AND (state = 'paid') = (num_nonnulls(number, to_name, from_day, until_day, try_id, paid_at) = 6)
                WHEN 'balance' THEN plan IS NULL AND num_nonnulls(from_day, until_day, ended_on) = 0 AND carried = 0 AND (state = 'paid') = (num_nonnulls(number, to_name, try_id, paid_at) = 4)
                ELSE false END);
        ");
    }
};
