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

            -- What people write next to a payment may hold more than the number: "9J70 KQ2M5T bKash, Labonee". Every one to four
            -- words in a row that are long enough could be it, and so could all of it.
            CREATE OR REPLACE FUNCTION trx_words(typed text) RETURNS text[]
                LANGUAGE sql IMMUTABLE PARALLEL SAFE SET search_path = pg_catalog, pg_temp
                AS $$ SELECT coalesce(array_agg(DISTINCT public.trx_key(k.run)), '{}')
                        FROM (SELECT string_to_array(btrim(regexp_replace(replace(replace(upper(translate(typed, '০১২৩৪৫৬৭৮৯', '0123456789')), 'TRXID', ' '), 'TXNID', ' '), '[^A-Z0-9]+', ' ', 'g')), ' ') AS w) a
                       CROSS JOIN LATERAL (SELECT array_to_string(a.w[i:i + n], '') AS run FROM generate_subscripts(a.w, 1) i CROSS JOIN generate_series(0, 3) n
                                           UNION SELECT array_to_string(a.w, '')) k
                       WHERE length(k.run) BETWEEN 6 AND 60 $$;

            -- The words in it that look like the number of a transaction and like nothing else: letters with digits, or a long row
            -- of digits. A phone number, a date or a name can stand next to many payments.
            CREATE OR REPLACE FUNCTION trx_like(typed text) RETURNS text[]
                LANGUAGE sql IMMUTABLE PARALLEL SAFE SET search_path = pg_catalog, pg_temp
                AS $$ SELECT coalesce(array_agg(DISTINCT public.trx_key(t.word)), '{}')
                        FROM (SELECT regexp_replace(part, '[^A-Z0-9]', '', 'g') AS word FROM regexp_split_to_table(replace(replace(upper(translate(typed, '০১২৩৪৫৬৭৮৯', '0123456789')), 'TRXID', ' '), 'TXNID', ' '), '[[:space:],;:()]+') part) t
                       WHERE length(t.word) BETWEEN 6 AND 40 AND t.word ~ '[0-9]' AND (t.word ~ '[A-Z]' OR length(t.word) >= 10) AND t.word !~ '^(88)?01[3-9][0-9]{8}$' $$;
            CREATE INDEX payments_by_hand_trx ON order_payments USING gin (public.trx_words(reference)) WHERE reference IS NOT NULL AND claim_id IS NULL AND try_id IS NULL AND amount > 0;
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

            -- Whoever says something about a transaction waits for the one who is saying something about the same one.
            CREATE OR REPLACE FUNCTION hold_trx(keys text[]) RETURNS void
                LANGUAGE plpgsql SET search_path = pg_catalog, pg_temp
                AS $$ DECLARE k text; BEGIN
                    FOR k IN SELECT DISTINCT x FROM unnest(keys) x ORDER BY x LOOP
                        PERFORM pg_advisory_xact_lock(hashtextextended('trx ' || k, 0));
                    END LOOP;
                END $$;

            -- The one rule: whether this money counts somewhere already. As a claim, written by hand, or through the page of bKash.
            CREATE OR REPLACE FUNCTION trx_counts(shops bigint[], key text, own bigint) RETURNS boolean
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT EXISTS (SELECT FROM public.pay_claims c
                                      WHERE c.trx_key = key AND c.shop_id = ANY (shops) AND c.id IS DISTINCT FROM own AND (c.state = 'yes' OR c.reason IN ('went_back','written')))
                          OR EXISTS (SELECT FROM public.order_payments p
                                      WHERE public.trx_words(p.reference) @> ARRAY[key] AND p.shop_id = ANY (shops) AND p.reference IS NOT NULL AND p.claim_id IS NULL AND p.try_id IS NULL AND p.amount > 0)
                          OR EXISTS (SELECT FROM public.pay_tries t WHERE public.trx_key(t.trx_id) = key AND t.trx_id IS NOT NULL AND t.shop_id = ANY (shops)) $$;

            -- A claim is only a word of the buyer. That the money came is said later, by the shop.
            CREATE OR REPLACE FUNCTION start_claim() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF NEW.state <> 'waiting' THEN
                        RAISE EXCEPTION 'A claim begins as a word of the buyer' USING ERRCODE = 'PS006';
                    END IF;
                    PERFORM public.hold_trx(ARRAY[public.trx_key(NEW.trx)]);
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
                        mine := ARRAY(SELECT public.shops_of_owner(NEW.shop_id));
                        PERFORM public.hold_trx(ARRAY[OLD.trx_key]);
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
                AS $$ DECLARE mine bigint[] := ARRAY(SELECT public.shops_of_owner(NEW.shop_id)); words text[] := public.trx_words(NEW.reference); likely text[] := public.trx_like(NEW.reference); BEGIN
                    PERFORM public.hold_trx(words);
                    IF EXISTS (SELECT FROM public.pay_claims c WHERE c.trx_key = ANY (words) AND c.shop_id = ANY (mine) AND c.state = 'yes')
                       OR EXISTS (SELECT FROM public.pay_tries t WHERE public.trx_key(t.trx_id) = ANY (words) AND t.trx_id IS NOT NULL AND t.shop_id = ANY (mine)) THEN
                        RAISE EXCEPTION 'This money counts already' USING ERRCODE = 'PS014';
                    END IF;
                    -- Written by hand twice is mostly a slip. Who sends one sum for two orders has to be said.
                    IF NOT NEW.again AND likely <> '{}' AND EXISTS (SELECT FROM public.order_payments p WHERE public.trx_words(p.reference) && likely AND p.shop_id = ANY (mine) AND p.reference IS NOT NULL AND p.claim_id IS NULL AND p.try_id IS NULL AND p.amount > 0) THEN
                        RAISE EXCEPTION 'This number is written down already' USING ERRCODE = 'PS015';
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER hand_is_new BEFORE INSERT ON order_payments FOR EACH ROW
                WHEN (NEW.reference IS NOT NULL AND NEW.claim_id IS NULL AND NEW.try_id IS NULL AND NEW.back_id IS NULL AND NEW.amount > 0) EXECUTE FUNCTION hand_is_new();

            -- And what came through the page of bKash does not go on an order if somebody has counted it before.
            CREATE OR REPLACE FUNCTION page_is_new() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE mine bigint[] := ARRAY(SELECT public.shops_of_owner(NEW.shop_id)); k text := public.trx_key(NEW.reference); BEGIN
                    PERFORM public.hold_trx(ARRAY[k]);
                    IF EXISTS (SELECT FROM public.pay_claims c WHERE c.trx_key = k AND c.shop_id = ANY (mine) AND (c.state = 'yes' OR c.reason IN ('went_back','written')))
                       OR EXISTS (SELECT FROM public.order_payments p WHERE public.trx_words(p.reference) @> ARRAY[k] AND p.shop_id = ANY (mine) AND p.reference IS NOT NULL AND p.claim_id IS NULL AND p.try_id IS NULL AND p.amount > 0) THEN
                        RAISE EXCEPTION 'This money counts already' USING ERRCODE = 'PS014';
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER page_is_new BEFORE INSERT ON order_payments FOR EACH ROW
                WHEN (NEW.try_id IS NOT NULL AND NEW.reference IS NOT NULL AND NEW.amount > 0) EXECUTE FUNCTION page_is_new();

            REVOKE ALL ON FUNCTION trx_key(text), trx_words(text), trx_like(text), shops_of_owner(bigint), hold_trx(text[]), trx_counts(bigint[], text, bigint), hand_is_new(), page_is_new(), start_claim(), decide_claim(), claim_fits() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION trx_key(text), trx_words(text), trx_like(text) TO poshora_app;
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
            DROP INDEX payments_by_hand_trx, tries_trx_key;
            ALTER TABLE order_payments DROP CONSTRAINT payments_how, DROP CONSTRAINT payments_one_source;
            ALTER TABLE order_payments ADD CONSTRAINT payments_how CHECK (how IN ('cash','bkash','nagad','rocket','bank'));
        SQL);
        Schema::table('order_payments', function (Blueprint $table) {
            $table->dropForeign(['shop_id', 'claim_id']);
            $table->dropColumn(['claim_id', 'again']);
        });
        DB::unprepared(<<<SQL
            ALTER TABLE order_payments ADD CONSTRAINT payments_one_source CHECK ($sources);
            ALTER TABLE shop_fronts DROP CONSTRAINT fronts_ahead;
            DROP TABLE pay_claims, pay_numbers;
            DROP FUNCTION start_claim(), decide_claim(), claim_fits(), hand_is_new(), page_is_new(), trx_counts(bigint[], text, bigint), hold_trx(text[]), shops_of_owner(bigint), trx_like(text), trx_words(text), trx_key(text);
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
