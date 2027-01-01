<?php

use App\Support\ChangeFunction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Money that a buyer sends to the seller's own number, and says so with the number of the transaction. */
return new class extends Migration
{
    private const TABLES = ['pay_numbers', 'pay_claims'];

    private const WAYS = "'bkash','nagad','rocket','upay','cellfin','bank'";

    private const SOURCES = 'num_nonnulls(try_id, back_id) <= 1';

    private const BIN = "OR EXISTS (SELECT 1 FROM public.pay_tries t WHERE t.order_id = NEW.id AND t.state IN ('paying','unsure','paid'))";

    private const PARCEL = "RAISE EXCEPTION 'Money of the buyer is on its way' USING ERRCODE = 'PS008';";

    public function up(): void
    {
        Schema::create('pay_numbers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('how', 8);
            // Whether the buyer has to choose "Send money", "Cash out" or "Payment" in the app. A bank has none.
            $table->string('kind', 8)->nullable();
            $table->string('number', 30);
            $table->string('holder', 80)->nullable();
            $table->string('bank', 80)->nullable();
            $table->string('branch', 80)->nullable();
            $table->string('routing', 9)->nullable();
            // Hundredths of a percent: 185 is 1.85 percent.
            $table->smallInteger('charge')->default(0);
            $table->boolean('is_on')->default(true);
            $table->timestampsTz();
            $table->unique(['shop_id', 'how']);
        });

        Schema::create('pay_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->uuid('once_key');
            $table->string('how', 8);
            // Where the page told the buyer to send it. The number of the shop may change later.
            $table->string('sent_to', 30);
            // Capitals, without blanks.
            $table->string('trx', 40);
            // The number it came from, as the buyer typed it.
            $table->string('sender', 20)->nullable();
            // Poisha: what is for the order, and the charge of the wallet on top of it.
            $table->bigInteger('asked');
            $table->bigInteger('charge')->default(0);
            // What really came, once somebody has seen it.
            $table->bigInteger('came')->nullable();
            $table->string('state', 8)->default('waiting');
            $table->string('reason', 12)->nullable();
            $table->boolean('by_itself')->default(false);
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('by_name', 80)->nullable();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            // Only a claim that brought nothing goes with its order: order_to_bin() keeps all others.
            $table->foreign(['shop_id', 'order_id'])->references(['shop_id', 'id'])->on('orders')->cascadeOnDelete();
            $table->unique(['shop_id', 'id']);
            $table->unique(['shop_id', 'once_key']);
            $table->index(['order_id', 'id']);
        });

        Schema::table('order_payments', function (Blueprint $table) {
            $table->unsignedBigInteger('claim_id')->nullable()->unique();
            // Somebody has said that one payment is for more than one order, so its number may stand here once more.
            $table->boolean('again')->default(false);
            $table->foreign(['shop_id', 'claim_id'])->references(['shop_id', 'id'])->on('pay_claims')->noActionOnDelete();
        });

        Schema::table('shop_fronts', function (Blueprint $table) {
            // What every buyer is asked for before the parcel leaves. The amount is poisha for "sum" and a whole percent for "percent".
            $table->string('ahead', 8)->default('nothing');
            $table->bigInteger('ahead_amount')->nullable();
        });

        $ways = self::WAYS;
        DB::unprepared(<<<'SQL'
            -- One transaction, however it is written: without blanks and strokes, and with one sign for those that look alike.
            CREATE OR REPLACE FUNCTION trx_key(typed text) RETURNS text
                LANGUAGE sql IMMUTABLE PARALLEL SAFE SET search_path = pg_catalog, pg_temp
                AS $$ SELECT translate(regexp_replace(upper(translate(typed, '০১২৩৪৫৬৭৮৯', '0123456789')), '[^A-Z0-9]', '', 'g'), 'OIL', '011') $$;
            ALTER TABLE pay_claims ADD COLUMN trx_key text GENERATED ALWAYS AS (public.trx_key(trx)) STORED;

            -- Whether this number stands in what somebody wrote: "9J70 KQ2M5T bKash, Labonee", "Trx9J70KQ2M5T". The one rule for it.
            -- A number of digits only may not be a piece of a longer one, such as a phone number. What stands next to it is looked at
            -- as it was written: the "o" of "No1001791096" is no digit.
            CREATE OR REPLACE FUNCTION trx_stands(k text, typed text) RETURNS boolean
                LANGUAGE sql IMMUTABLE PARALLEL SAFE SET search_path = pg_catalog, pg_temp
                AS $$ SELECT length(k) >= 6 AND position(k IN public.trx_key(typed)) > 0
                         AND (k ~ '[A-Z]' OR regexp_replace(upper(translate(typed, '০১২৩৪৫৬৭৮৯', '0123456789')), '[^A-Z0-9]+', ' ', 'g')
                                             ~ ('(?<![0-9])' || replace(replace(regexp_replace(k, '(.)(?=.)', '\1 ?', 'g'), '0', '[0O]'), '1', '[1IL]') || '(?![0-9])')) $$;

            -- Everything in it that could be a number. Only to find the few lines for which trx_stands() is asked.
            CREATE OR REPLACE FUNCTION trx_parts(typed text) RETURNS text[]
                LANGUAGE sql IMMUTABLE PARALLEL SAFE SET search_path = pg_catalog, pg_temp
                AS $$ SELECT coalesce(array_agg(DISTINCT substr(k, i, n)), '{}')
                        FROM public.trx_key(typed) k CROSS JOIN generate_series(1, length(k)) i CROSS JOIN LATERAL generate_series(6, least(40, length(k) - i + 1)) n $$;

            -- What looks like the number of a transaction and like nothing else. A phone number, a date, a sum or a name can stand
            -- next to many payments. This only decides whether somebody is asked, so a word too many does no harm.
            CREATE OR REPLACE FUNCTION trx_numbers(typed text) RETURNS text[]
                LANGUAGE sql IMMUTABLE PARALLEL SAFE SET search_path = pg_catalog, pg_temp
                AS $$ WITH bare AS (
                          SELECT regexp_replace(regexp_replace(regexp_replace(regexp_replace(regexp_replace(translate(typed, '০১২৩৪৫৬৭৮৯', '0123456789'),
                                     '(?<![0-9])([+]?88)?[ -]?01[3-9][ -]?[0-9]{2}[ -]?[0-9]{6}(?![0-9])', ' ', 'g'),
                                     '(?<![0-9])[0-9]{1,2}[/.-][0-9]{1,2}[/.-][0-9]{2,4}(?![0-9])', ' ', 'g'),
                                     '(?<![0-9])[0-9]{1,2}[ -]?(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*[ -]?[0-9]{2,4}(?![0-9a-z])', ' ', 'gi'),
                                     '\m(tk|bdt|taka)[.]? ?[0-9][0-9,.]*(?![0-9a-z])', ' ', 'gi'),
                                     '\m(trx ?id|txn ?id|tx ?id|tid|transaction( ?id)?|order)|trx|txn|bkash|nagad|rocket|upay|cellfin', ' ', 'gi') AS t
                      ), pieces AS (
                          SELECT array_agg(s.piece ORDER BY s.nr) AS w
                            FROM (SELECT regexp_replace(part, '[^A-Za-z0-9]', '', 'g') AS piece, nr FROM bare, regexp_split_to_table(bare.t, '[[:space:],;:()#.]+') WITH ORDINALITY AS x (part, nr)) s WHERE s.piece <> ''
                      ), found AS (
                          SELECT upper(w[i]) AS word FROM pieces, generate_subscripts(w, 1) i
                           WHERE (w[i] ~* '^(?=.*[0-9])(?=.*[a-z]).{6,}$' AND (w[i] ~ '^[A-Z0-9]{8}$' OR w[i] !~* '^[a-z]{4,7}[0-9]{1,2}$'))
                              OR (w[i] ~ '^[0-9]{8,}$' AND w[i] !~ '^(0[1-9]|[12][0-9]|3[01])(0[1-9]|1[0-2])20[0-9]{2}$')
                              OR w[i] ~ '^([A-Z]{8}|[A-Z]{10})$'
                          UNION
                          -- Written with blanks in it: short pieces in a row, the first and the last with a digit.
                          SELECT upper(array_to_string(w[i:i + n], '')) FROM pieces, generate_subscripts(w, 1) i, generate_series(1, 5) n
                           WHERE i + n <= cardinality(w) AND w[i] ~ '[0-9]' AND w[i + n] ~ '[0-9]' AND NOT EXISTS (SELECT FROM unnest(w[i:i + n]) p WHERE length(p) > 6)
                             AND array_to_string(w[i:i + n], '') ~ '^.{8,40}$' AND array_to_string(w[i:i + n], '') ~ '([0-9].*){4}'
                      ) SELECT coalesce(array_agg(DISTINCT public.trx_key(word)), '{}') FROM found WHERE length(word) <= 40 $$;
            ALTER TABLE order_payments ADD COLUMN reference_plain text GENERATED ALWAYS AS (public.trx_key(reference)) STORED;
            -- All that is asked about a line stands in the index, so the lines of a shop are looked through without the table.
            CREATE INDEX payments_by_hand ON order_payments (shop_id) INCLUDE (reference_plain, reference) WHERE reference IS NOT NULL AND claim_id IS NULL AND try_id IS NULL AND amount > 0;
            CREATE INDEX claims_trx_key ON pay_claims (trx_key);
            CREATE INDEX claims_by_itself ON pay_claims (shop_id, decided_at) WHERE by_itself;
            CREATE INDEX tries_trx_key ON pay_tries (public.trx_key(trx_id)) WHERE trx_id IS NOT NULL;
        SQL);
        DB::unprepared(<<<SQL
            ALTER TABLE pay_numbers ADD CONSTRAINT numbers_words CHECK (how IN ($ways) AND (how = 'bank') = (kind IS NULL) AND (kind IS NULL OR kind IN ('personal','agent','merchant')) AND (how <> 'bank' OR bank IS NOT NULL AND holder IS NOT NULL));
            ALTER TABLE pay_numbers ADD CONSTRAINT numbers_charge CHECK (charge BETWEEN 0 AND 500);
            ALTER TABLE pay_claims ADD CONSTRAINT claims_words CHECK (how IN ($ways) AND state IN ('waiting','yes','no') AND trx ~ '^[A-Z0-9/-]{4,40}$' AND trx_key ~ '^[A-Z0-9]{4,40}$');
            ALTER TABLE pay_claims ADD CONSTRAINT claims_sums CHECK (asked > 0 AND charge >= 0 AND coalesce(came, 1) > 0);
            ALTER TABLE pay_claims ADD CONSTRAINT claims_end CHECK ((state = 'no') = (reason IS NOT NULL) AND (reason IS NULL OR reason IN ('not_come','went_back','written')) AND (state = 'waiting') = (decided_at IS NULL) AND (state = 'yes') = (came IS NOT NULL) AND (NOT by_itself OR state = 'yes'));
            -- One transaction pays once. Only "nothing came" lets go of it, so a slip of a stranger does not stop the one who really paid.
            -- Under which wallet it was said makes no difference: that is easily chosen wrong, by a buyer and by the shop.
            CREATE UNIQUE INDEX claims_one_trx ON pay_claims (shop_id, trx_key) WHERE state <> 'no' OR reason <> 'not_come';
            CREATE UNIQUE INDEX claims_one_open ON pay_claims (order_id) WHERE state = 'waiting';
            CREATE INDEX claims_to_look_at ON pay_claims (shop_id, id) WHERE state = 'waiting';
            ALTER TABLE order_payments DROP CONSTRAINT payments_how, DROP CONSTRAINT payments_one_source;
            ALTER TABLE order_payments ADD CONSTRAINT payments_how CHECK (how IN ('cash',$ways));
            ALTER TABLE order_payments ADD CONSTRAINT payments_one_source CHECK (num_nonnulls(try_id, back_id, claim_id) <= 1);
            ALTER TABLE shop_fronts ADD CONSTRAINT fronts_ahead CHECK (CASE ahead WHEN 'sum' THEN ahead_amount BETWEEN 100 AND 100000000 WHEN 'percent' THEN ahead_amount BETWEEN 1 AND 99 ELSE ahead IN ('nothing','delivery','all') AND ahead_amount IS NULL END IS TRUE);
        SQL);
        DB::unprepared(<<<'SQL'
            -- One owner may have two shops with one wallet, so theirs are looked at together.
            CREATE OR REPLACE FUNCTION shops_of_owner(shop bigint) RETURNS SETOF bigint
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT shop UNION SELECT b.shop_id FROM public.shop_members a JOIN public.shop_members b ON b.user_id = a.user_id AND b.role = 'owner' WHERE a.shop_id = shop AND a.role = 'owner' $$;

            -- Whoever says that money came waits for the one who is saying it in the same moment, in this shop or another one of the owner.
            CREATE OR REPLACE FUNCTION hold_money(shop bigint) RETURNS bigint[]
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE mine bigint[] := ARRAY(SELECT s FROM public.shops_of_owner(shop) s ORDER BY s); one bigint; BEGIN
                    FOREACH one IN ARRAY mine LOOP
                        PERFORM pg_advisory_xact_lock(hashtextextended('money ' || one, 0));
                    END LOOP;
                    RETURN mine;
                END $$;

            CREATE OR REPLACE FUNCTION hand_counts(shops bigint[], key text) RETURNS boolean
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT EXISTS (SELECT FROM public.order_payments p
                                      WHERE p.shop_id = ANY (shops) AND position(key IN p.reference_plain) > 0 AND public.trx_stands(key, p.reference)
                                        AND p.reference IS NOT NULL AND p.claim_id IS NULL AND p.try_id IS NULL AND p.amount > 0) $$;

            -- The one rule: whether this money counts somewhere already. As a claim, written by hand, or through the page of bKash.
            CREATE OR REPLACE FUNCTION trx_counts(shops bigint[], key text, own bigint) RETURNS boolean
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT EXISTS (SELECT FROM public.pay_claims c
                                      WHERE c.trx_key = key AND c.shop_id = ANY (shops) AND c.id IS DISTINCT FROM own AND (c.state = 'yes' OR c.reason IN ('went_back','written')))
                          OR public.hand_counts(shops, key)
                          OR EXISTS (SELECT FROM public.pay_tries t WHERE public.trx_key(t.trx_id) = key AND t.trx_id IS NOT NULL AND t.shop_id = ANY (shops)) $$;

            -- A claim is only a word of the buyer. That the money came is said later, by the shop.
            CREATE OR REPLACE FUNCTION start_claim() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF NEW.state <> 'waiting' THEN
                        RAISE EXCEPTION 'A claim begins as a word of the buyer' USING ERRCODE = 'PS006';
                    END IF;
                    PERFORM public.hold_money(NEW.shop_id);
                    -- Only this shop is asked here: the answer goes to a stranger, and another shop is none of their business.
                    IF NEW.shop_id IS NOT DISTINCT FROM public.current_shop() AND public.trx_counts(ARRAY[NEW.shop_id], public.trx_key(NEW.trx), NULL) THEN
                        RAISE EXCEPTION 'This money counts already' USING ERRCODE = '23505';
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER start BEFORE INSERT ON pay_claims FOR EACH ROW EXECUTE FUNCTION start_claim();

            CREATE OR REPLACE FUNCTION decide_claim() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE mine bigint[]; BEGIN
                    IF OLD.state <> 'waiting' OR OLD.shop_id IS DISTINCT FROM public.current_shop() THEN
                        RAISE EXCEPTION 'This claim is decided' USING ERRCODE = 'PS006';
                    END IF;
                    IF NEW.state = 'yes' THEN
                        mine := public.hold_money(NEW.shop_id);
                        IF public.trx_counts(mine, OLD.trx_key, NEW.id) THEN
                            RAISE EXCEPTION 'This money counts already' USING ERRCODE = '23505';
                        END IF;
                        -- A person has looked and said that it is not there. A message on a phone is no reason to know better.
                        IF NEW.by_itself AND EXISTS (SELECT FROM public.pay_claims c WHERE c.trx_key = OLD.trx_key AND c.shop_id = ANY (mine) AND c.reason = 'not_come') THEN
                            RAISE EXCEPTION 'A person has said that it did not come' USING ERRCODE = 'PS006';
                        END IF;
                    END IF;
                    NEW.decided_at := clock_timestamp();
                    NEW.user_id := public.current_person();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER decide BEFORE UPDATE ON pay_claims FOR EACH ROW EXECUTE FUNCTION decide_claim();

            -- A line that names a claim says no more than came, and not before somebody has seen it.
            CREATE OR REPLACE FUNCTION claim_fits() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF NOT EXISTS (SELECT FROM public.pay_claims c WHERE c.id = NEW.claim_id AND c.shop_id = NEW.shop_id AND c.order_id = NEW.order_id AND c.state = 'yes' AND c.how = NEW.how AND NEW.amount BETWEEN 1 AND c.came) THEN
                        RAISE EXCEPTION 'The line does not say what came' USING ERRCODE = 'PS009';
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER fits_claim BEFORE INSERT ON order_payments FOR EACH ROW WHEN (NEW.claim_id IS NOT NULL) EXECUTE FUNCTION claim_fits();

            -- The other way round: what a claim has paid is not written by hand once more. While it waits, writing is the answer to it.
            CREATE OR REPLACE FUNCTION hand_is_new() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE mine bigint[] := public.hold_money(NEW.shop_id); parts text[] := public.trx_parts(NEW.reference); numbers text[] := public.trx_numbers(NEW.reference); BEGIN
                    IF EXISTS (SELECT FROM public.pay_claims c WHERE c.trx_key = ANY (parts) AND c.shop_id = ANY (mine) AND c.state = 'yes' AND public.trx_stands(c.trx_key, NEW.reference))
                       OR EXISTS (SELECT FROM public.pay_tries t WHERE public.trx_key(t.trx_id) = ANY (parts) AND t.trx_id IS NOT NULL AND t.shop_id = ANY (mine) AND public.trx_stands(public.trx_key(t.trx_id), NEW.reference)) THEN
                        RAISE EXCEPTION 'This money counts already' USING ERRCODE = 'PS014';
                    END IF;
                    -- Written by hand twice, or after it was sent back, is mostly a slip. Who means it has to say so.
                    IF NOT NEW.again AND (EXISTS (SELECT FROM unnest(numbers) n WHERE public.hand_counts(mine, n))
                       OR EXISTS (SELECT FROM public.pay_claims c WHERE c.trx_key = ANY (parts) AND c.shop_id = ANY (mine) AND c.reason = 'went_back' AND public.trx_stands(c.trx_key, NEW.reference))) THEN
                        RAISE EXCEPTION 'This number is written down already' USING ERRCODE = 'PS015';
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER hand_is_new BEFORE INSERT ON order_payments FOR EACH ROW
                WHEN (NEW.reference IS NOT NULL AND NEW.claim_id IS NULL AND NEW.try_id IS NULL AND NEW.back_id IS NULL AND NEW.amount > 0) EXECUTE FUNCTION hand_is_new();

            -- And what came through the page of bKash does not go on an order if somebody has counted it before.
            CREATE OR REPLACE FUNCTION try_counts_elsewhere(shops bigint[], k text) RETURNS boolean
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT public.hand_counts(shops, k) OR EXISTS (SELECT FROM public.pay_claims c WHERE c.trx_key = k AND c.shop_id = ANY (shops) AND (c.state = 'yes' OR c.reason IN ('went_back','written'))) $$;

            CREATE OR REPLACE FUNCTION page_is_new() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                -- First wait, then ask, as two steps: a question that waits by itself still sees what was there before the wait.
                AS $$ DECLARE mine bigint[] := public.hold_money(NEW.shop_id); BEGIN
                    IF public.try_counts_elsewhere(mine, public.trx_key(NEW.reference)) THEN
                        RAISE EXCEPTION 'This money counts already' USING ERRCODE = 'PS014';
                    END IF;
                    RETURN NEW;
                END $$;

            -- The same question for the program, when an order takes no more and somebody has to know why.
            CREATE OR REPLACE FUNCTION try_is_counted(try bigint) RETURNS boolean
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT coalesce((SELECT public.try_counts_elsewhere(ARRAY(SELECT public.shops_of_owner(t.shop_id)), public.trx_key(t.trx_id)) FROM public.pay_tries t WHERE t.id = try AND t.shop_id = public.current_shop() AND t.trx_id IS NOT NULL), false) $$;
            CREATE TRIGGER page_is_new BEFORE INSERT ON order_payments FOR EACH ROW
                WHEN (NEW.try_id IS NOT NULL AND NEW.reference IS NOT NULL AND NEW.amount > 0) EXECUTE FUNCTION page_is_new();

            REVOKE ALL ON FUNCTION trx_key(text), trx_stands(text, text), trx_parts(text), trx_numbers(text), shops_of_owner(bigint), hold_money(bigint), hand_counts(bigint[], text), trx_counts(bigint[], text, bigint), try_counts_elsewhere(bigint[], text), try_is_counted(bigint), hand_is_new(), page_is_new(), start_claim(), decide_claim(), claim_fits() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION trx_key(text), trx_stands(text, text), trx_numbers(text), try_is_counted(bigint) TO poshora_app;
            GRANT SELECT, INSERT, UPDATE ON pay_numbers TO poshora_app;
            GRANT SELECT, INSERT ON pay_claims TO poshora_app;
            GRANT UPDATE (state, reason, came, by_itself, by_name) ON pay_claims TO poshora_app;
            GRANT UPDATE (ahead, ahead_amount) ON shop_fronts TO poshora_app;
            GRANT USAGE ON SEQUENCE pay_numbers_id_seq, pay_claims_id_seq TO poshora_app;
        SQL);
        // The rider is told once what to collect, so a parcel waits for the word of the shop.
        ChangeFunction::text('parcel_waits_for_back()', self::PARCEL."\n            END IF;", self::PARCEL."\n            END IF;".$this->parcel());
        ChangeFunction::text('order_to_bin()', self::BIN, self::BIN.$this->bin());

        foreach (self::TABLES as $table) {
            DB::unprepared("
                ALTER TABLE $table ENABLE ROW LEVEL SECURITY;
                CREATE POLICY own_shop ON $table USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            ");
        }
    }

    public function down(): void
    {
        if (DB::table('pay_claims')->exists() || DB::table('pay_numbers')->exists() || DB::table('shop_fronts')->where('ahead', '<>', 'nothing')->exists() || DB::table('order_payments')->whereIn('how', ['upay', 'cellfin'])->exists()) {
            throw new RuntimeException('There are numbers for payments or claims that the older version does not know.');
        }

        ChangeFunction::text('parcel_waits_for_back()', $this->parcel(), '');
        ChangeFunction::text('order_to_bin()', $this->bin(), '');
        $sources = self::SOURCES;
        DB::unprepared(<<<'SQL'
            DROP TRIGGER fits_claim ON order_payments;
            DROP TRIGGER hand_is_new ON order_payments;
            DROP TRIGGER page_is_new ON order_payments;
            DROP INDEX payments_by_hand, tries_trx_key;
            ALTER TABLE order_payments DROP CONSTRAINT payments_how, DROP CONSTRAINT payments_one_source;
            ALTER TABLE order_payments ADD CONSTRAINT payments_how CHECK (how IN ('cash','bkash','nagad','rocket','bank'));
        SQL);
        Schema::table('order_payments', function (Blueprint $table) {
            $table->dropForeign(['shop_id', 'claim_id']);
            $table->dropColumn(['claim_id', 'again', 'reference_plain']);
        });
        DB::unprepared(<<<SQL
            ALTER TABLE order_payments ADD CONSTRAINT payments_one_source CHECK ($sources);
            ALTER TABLE shop_fronts DROP CONSTRAINT fronts_ahead;
            DROP TABLE pay_claims, pay_numbers;
            DROP FUNCTION start_claim(), decide_claim(), claim_fits(), hand_is_new(), page_is_new(), try_is_counted(bigint), try_counts_elsewhere(bigint[], text), trx_counts(bigint[], text, bigint), hand_counts(bigint[], text), hold_money(bigint), shops_of_owner(bigint), trx_numbers(text), trx_parts(text), trx_stands(text, text), trx_key(text);
        SQL);
        Schema::table('shop_fronts', fn (Blueprint $table) => $table->dropColumn(['ahead', 'ahead_amount']));
    }

    private function parcel(): string
    {
        return <<<'SQL'

                    IF EXISTS (SELECT 1 FROM public.pay_claims c WHERE c.order_id = NEW.order_id AND c.state = 'waiting')
                       AND (NEW.account_id IS NOT NULL OR EXISTS (SELECT 1 FROM public.orders o WHERE o.id = NEW.order_id AND o.state <> 'sent')) THEN
                        RAISE EXCEPTION 'Nobody has looked whether the money came' USING ERRCODE = 'PS008';
                    END IF;
SQL;
    }

    private function bin(): string
    {
        return "\n                       OR EXISTS (SELECT 1 FROM public.pay_claims c WHERE c.order_id = NEW.id AND (c.state <> 'no' OR c.reason <> 'not_come'))";
    }
};
