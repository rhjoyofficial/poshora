<?php

use App\Support\ChangeFunction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Money that a shop has with us beforehand. SMS and wishes in the chat take from it. The
 * website cannot write a move: it asks for a thing, and the database knows what that costs.
 */
return new class extends Migration
{
    private const TABLES = ['wallets', 'wallet_moves'];

    /** Where the rules of the step before get a second case. */
    private const START_BILL = 'SELECT p.price INTO STRICT NEW.price FROM public.plans p WHERE p.code = NEW.plan;';

    private const START_TOP_UP = <<<'SQL'
        IF NEW.what = 'balance' THEN
                        NEW.plan := NULL; NEW.months := 1;
                        SELECT c.amount INTO STRICT NEW.price FROM public.top_up_choices c WHERE c.amount = NEW.price;
                    ELSE
                        SELECT p.price INTO STRICT NEW.price FROM public.plans p WHERE p.code = NEW.plan;
                    END IF;
        SQL;

    private const SETTLE_BILL = 'SELECT * INTO terms FROM public.plan_terms(b.plan, b.months);';

    private const SETTLE_TOP_UP = <<<'SQL'
        IF b.what = 'balance' THEN
                        INSERT INTO public.bill_numbers AS c (year, last) VALUES (extract(year FROM today)::smallint, 1)
                            ON CONFLICT (year) DO UPDATE SET last = c.last + 1 RETURNING c.last INTO n;
                        UPDATE public.bills x SET state = 'paid', number = 'P-' || extract(year FROM today)::integer || '-' || lpad(n::text, greatest(5, length(n::text)), '0'),
                               to_name = (SELECT s.name FROM public.shops s WHERE s.id = b.shop_id), try_id = t.id, paid_at = t.paid_at
                         WHERE x.id = b.id;
                        PERFORM public.move_money(b.shop_id, 'paid_in', b.amount, bill => b.id);
                        PERFORM public.move_money(b.shop_id, 'bonus', c.bonus, bill => b.id) FROM public.top_up_choices c WHERE c.amount = b.amount AND c.bonus > 0;
                        UPDATE public.pay_tries x SET placed_at = now() WHERE x.id = t.id;
                        RETURN b.id;
                    END IF;
                    SELECT * INTO terms FROM public.plan_terms(b.plan, b.months);
        SQL;

    private const WAKE = "ended_at = clock_timestamp() WHERE id = t.id;\n";

    private const WAKE_AND_PAY_BACK = "ended_at = clock_timestamp() WHERE id = t.id;\n                        PERFORM public.pay_back(t.shop_id, turn => t.id);\n";

    public function up(): void
    {
        // Poisha. A new price is a new line, so old moves can still be explained.
        Schema::create('use_prices', function (Blueprint $table) {
            $table->string('what', 8);
            $table->date('from_day');
            $table->integer('price');
            $table->primary(['what', 'from_day']);
        });
        DB::table('use_prices')->insert([
            ['what' => 'sms', 'from_day' => '2026-01-01', 'price' => 50],
            ['what' => 'wish', 'from_day' => '2026-01-01', 'price' => 100],
            // What a first shop gets to try it, once for each owner.
            ['what' => 'start', 'from_day' => '2026-01-01', 'price' => 1000],
        ]);

        Schema::create('top_up_choices', function (Blueprint $table) {
            $table->bigInteger('amount')->primary();
            $table->bigInteger('bonus')->default(0);
        });
        DB::table('top_up_choices')->insert(array_map(fn (int $taka) => ['amount' => $taka * 100], [100, 300, 500, 1000]));

        Schema::create('wallets', function (Blueprint $table) {
            $table->foreignId('shop_id')->primary()->constrained()->cascadeOnDelete();
            $table->bigInteger('balance')->default(0);
            // How low it was when the owner was told. Empty again after money came in.
            $table->string('told', 5)->nullable();
        });

        Schema::create('wallet_moves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 8);
            $table->string('what', 8)->nullable();
            $table->integer('units')->nullable();
            $table->integer('price')->nullable();
            $table->bigInteger('amount');
            $table->bigInteger('left_after');
            $table->unsignedBigInteger('bill_id')->nullable();
            $table->unsignedBigInteger('message_id')->nullable();
            $table->unsignedBigInteger('turn_id')->nullable();
            // For what came back: the move that had taken it. Messages and wishes are forgotten, this stays.
            $table->unsignedBigInteger('of_move')->nullable()->unique();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign(['shop_id', 'bill_id'])->references(['shop_id', 'id'])->on('bills')->noActionOnDelete();
            $table->index(['shop_id', 'id']);
        });

        Schema::table('bills', function (Blueprint $table) {
            $table->string('what', 8)->default('plan');
            $table->string('plan', 12)->nullable()->change();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE bills DROP CONSTRAINT bills_paid;
            ALTER TABLE bills ADD CONSTRAINT bills_paid CHECK (state IN ('open','paid') AND CASE what
                WHEN 'plan' THEN plan IS NOT NULL AND (state = 'paid') = (num_nonnulls(number, to_name, from_day, until_day, try_id, paid_at) = 6)
                WHEN 'balance' THEN plan IS NULL AND num_nonnulls(from_day, until_day, ended_on) = 0 AND carried = 0 AND (state = 'paid') = (num_nonnulls(number, to_name, try_id, paid_at) = 4)
                ELSE false END);
            ALTER TABLE use_prices ADD CONSTRAINT prices_known CHECK (what IN ('sms','wish','start') AND price >= 0);
            ALTER TABLE top_up_choices ADD CONSTRAINT choices_sums CHECK (amount > 0 AND bonus >= 0);
            ALTER TABLE wallets ADD CONSTRAINT wallets_never_under_zero CHECK (balance >= 0);
            ALTER TABLE wallets ADD CONSTRAINT wallets_told CHECK (told IN ('low','empty'));
            ALTER TABLE wallet_moves ADD CONSTRAINT moves_kind CHECK (CASE kind
                WHEN 'start' THEN amount > 0 AND num_nonnulls(what, units, price, bill_id, message_id, turn_id) = 0
                WHEN 'gift' THEN amount > 0 AND num_nonnulls(what, units, price, bill_id, message_id, turn_id) = 0
                WHEN 'paid_in' THEN amount > 0 AND bill_id IS NOT NULL
                WHEN 'bonus' THEN amount > 0 AND bill_id IS NOT NULL
                WHEN 'held' THEN what IS NOT NULL AND units > 0 AND amount = -(units::bigint * price)
                WHEN 'back' THEN what IS NOT NULL AND units > 0 AND amount = units::bigint * price
                ELSE false END AND (kind = 'back') = (of_move IS NOT NULL));
            CREATE UNIQUE INDEX moves_start_once ON wallet_moves (shop_id) WHERE kind = 'start';
            CREATE UNIQUE INDEX moves_once_a_bill ON wallet_moves (bill_id, kind) WHERE bill_id IS NOT NULL;
            CREATE UNIQUE INDEX moves_once_a_message ON wallet_moves (message_id, kind) WHERE message_id IS NOT NULL;
            CREATE UNIQUE INDEX moves_once_a_turn ON wallet_moves (turn_id, kind) WHERE turn_id IS NOT NULL;
            -- Messages are forgotten after a while. What they cost stays in the list.
            ALTER TABLE sent_messages ADD CONSTRAINT messages_of_shop UNIQUE (shop_id, id);
            ALTER TABLE wallet_moves ADD CONSTRAINT moves_message FOREIGN KEY (shop_id, message_id) REFERENCES sent_messages (shop_id, id) ON DELETE SET NULL (message_id);
            ALTER TABLE wallet_moves ADD CONSTRAINT moves_turn FOREIGN KEY (shop_id, turn_id) REFERENCES design_turns (shop_id, id) ON DELETE SET NULL (turn_id);

            CREATE OR REPLACE FUNCTION use_price(which text) RETURNS integer
                LANGUAGE sql STABLE SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT p.price FROM public.use_prices p WHERE p.what = which AND p.from_day <= (now() AT TIME ZONE 'Asia/Dhaka')::date ORDER BY p.from_day DESC LIMIT 1 $$;

            -- What a shop that has moved nothing yet will find: something to try it, but only in the first shop of its owner.
            -- Who had something to try. It stays when the shop is deleted, or a new shop would bring it again. Nobody but the functions here sees it.
            CREATE TABLE start_given (user_id bigint NOT NULL REFERENCES users (id) ON DELETE CASCADE, what varchar(8) NOT NULL, created_at timestamptz NOT NULL DEFAULT now(), PRIMARY KEY (user_id, what));
            ALTER TABLE start_given ENABLE ROW LEVEL SECURITY;

            CREATE OR REPLACE FUNCTION start_money(of_shop bigint) RETURNS bigint
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT CASE WHEN EXISTS (
                        SELECT FROM public.shop_members me JOIN public.start_given g ON g.user_id = me.user_id AND g.what = 'money'
                         WHERE me.shop_id = of_shop AND me.role = 'owner'
                      ) THEN 0 ELSE coalesce(public.use_price('start'), 0) END $$;

            CREATE OR REPLACE FUNCTION wallet_left() RETURNS bigint
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT CASE WHEN public.current_shop() IS NULL THEN 0 ELSE coalesce((SELECT w.balance FROM public.wallets w WHERE w.shop_id = public.current_shop()), public.start_money(public.current_shop())) END $$;

            -- The only place that writes a move. Not for the website.
            CREATE OR REPLACE FUNCTION move_money(of_shop bigint, which text, sum bigint, thing text DEFAULT NULL, many integer DEFAULT NULL, each integer DEFAULT NULL,
                                                  bill bigint DEFAULT NULL, message bigint DEFAULT NULL, turn bigint DEFAULT NULL, taken bigint DEFAULT NULL) RETURNS void
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE rest bigint; first bigint;
                BEGIN
                    -- A new wallet. The person is held, so that two first shops do not both get something.
                    IF NOT EXISTS (SELECT FROM public.wallets w WHERE w.shop_id = of_shop) THEN
                        PERFORM pg_advisory_xact_lock(hashtextextended('first wallet ' || m.user_id, 0)) FROM public.shop_members m WHERE m.shop_id = of_shop AND m.role = 'owner';
                        first := public.start_money(of_shop);
                        INSERT INTO public.wallets (shop_id, balance) VALUES (of_shop, first) ON CONFLICT DO NOTHING;
                        IF FOUND AND first > 0 THEN
                            INSERT INTO public.wallet_moves (shop_id, kind, amount, left_after) VALUES (of_shop, 'start', first, first);
                            INSERT INTO public.start_given (user_id, what) SELECT m.user_id, 'money' FROM public.shop_members m WHERE m.shop_id = of_shop AND m.role = 'owner' AND m.user_id IS NOT NULL ON CONFLICT DO NOTHING;
                        END IF;
                    END IF;
                    -- The lock on this row puts everybody in a line.
                    UPDATE public.wallets w SET balance = w.balance + sum, told = CASE WHEN which IN ('paid_in','gift') THEN NULL ELSE w.told END
                     WHERE w.shop_id = of_shop AND w.balance + sum >= 0 RETURNING w.balance INTO rest;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'There is not enough money for it' USING ERRCODE = 'PS013';
                    END IF;
                    INSERT INTO public.wallet_moves (shop_id, kind, what, units, price, amount, left_after, bill_id, message_id, turn_id, of_move, user_id, created_at)
                        VALUES (of_shop, which, thing, many, each, sum, rest, bill, message, turn, taken, public.current_person(), clock_timestamp());
                END $$;

            -- What was held for a message or a wish comes back, all of it or all but what was used. At the price it was held for. Once.
            CREATE OR REPLACE FUNCTION pay_back(of_shop bigint, message bigint DEFAULT NULL, turn bigint DEFAULT NULL, used integer DEFAULT 0) RETURNS void
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE h public.wallet_moves;
                BEGIN
                    SELECT * INTO h FROM public.wallet_moves m WHERE m.shop_id = of_shop AND m.kind = 'held' AND (m.message_id = message OR m.turn_id = turn) FOR UPDATE;
                    IF FOUND AND h.units > used AND NOT EXISTS (SELECT FROM public.wallet_moves m WHERE m.of_move = h.id) THEN
                        PERFORM public.move_money(of_shop, 'back', (h.units - used)::bigint * h.price, h.what, h.units - used, h.price, message => message, turn => turn, taken => h.id);
                    END IF;
                END $$;

            -- A message takes its money when it is written down, and gives it back when it surely did not go out.
            CREATE OR REPLACE FUNCTION pay_for_message() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE each integer := public.use_price('sms');
                BEGIN
                    IF TG_OP = 'INSERT' THEN
                        IF each > 0 THEN
                            PERFORM public.move_money(NEW.shop_id, 'held', -(NEW.parts::bigint * each), 'sms', NEW.parts::integer, each, message => NEW.id);
                        END IF;
                    ELSIF NEW.state IN ('failed','stopped') AND OLD.state NOT IN ('failed','stopped') THEN
                        PERFORM public.pay_back(NEW.shop_id, message => NEW.id);
                    END IF;
                    RETURN NULL;
                END $$;
            CREATE TRIGGER pay AFTER INSERT OR UPDATE OF state ON sent_messages FOR EACH ROW EXECUTE FUNCTION pay_for_message();

            -- An order that is deleted takes its messages with it. One that still waited will never go. When the whole shop goes, so does its money.
            CREATE OR REPLACE FUNCTION pay_back_dropped() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF EXISTS (SELECT FROM public.shops s WHERE s.id = OLD.shop_id) THEN
                        PERFORM public.pay_back(OLD.shop_id, message => OLD.id);
                    END IF;
                    RETURN OLD;
                END $$;
            CREATE TRIGGER pay_dropped BEFORE DELETE ON sent_messages FOR EACH ROW WHEN (OLD.state = 'waiting') EXECUTE FUNCTION pay_back_dropped();

            -- A row for a shop that has nothing and gets nothing, to write on that its owner was told.
            CREATE OR REPLACE FUNCTION open_wallet() RETURNS void
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ INSERT INTO public.wallets (shop_id, balance) SELECT public.current_shop(), 0 WHERE public.current_shop() IS NOT NULL AND public.start_money(public.current_shop()) = 0 ON CONFLICT DO NOTHING $$;

            CREATE OR REPLACE FUNCTION pay_for_wish(which bigint, many integer) RETURNS void
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE each integer := public.use_price('wish');
                BEGIN
                    PERFORM FROM public.design_turns t WHERE t.id = which AND t.shop_id = public.current_shop() AND t.state IN ('waiting','working');
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'No such wish in this shop' USING ERRCODE = 'PS404';
                    END IF;
                    IF each > 0 AND many > 0 THEN
                        PERFORM public.move_money(public.current_shop(), 'held', -(many::bigint * each), 'wish', many, each, turn => which);
                    END IF;
                END $$;

            CREATE OR REPLACE FUNCTION settle_wish(which bigint, used integer) RETURNS void
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    -- Only while it is being worked on. What is over was paid.
                    PERFORM FROM public.design_turns t WHERE t.id = which AND t.shop_id = public.current_shop() AND t.state IN ('waiting','working');
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'No such wish in this shop' USING ERRCODE = 'PS404';
                    END IF;
                    PERFORM public.pay_back(public.current_shop(), turn => which, used => greatest(0, used));
                END $$;

            REVOKE ALL ON FUNCTION pay_back_dropped(), open_wallet(), use_price(text), start_money(bigint), wallet_left(), pay_for_message(), pay_for_wish(bigint, integer), settle_wish(bigint, integer),
                move_money(bigint, text, bigint, text, integer, integer, bigint, bigint, bigint, bigint), pay_back(bigint, bigint, bigint, integer) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION open_wallet(), use_price(text), wallet_left(), pay_for_wish(bigint, integer), settle_wish(bigint, integer) TO poshora_app;
            GRANT SELECT ON use_prices, top_up_choices, wallets, wallet_moves TO poshora_app;
            GRANT UPDATE (told) ON wallets TO poshora_app;
        SQL);

        foreach (self::TABLES as $table) {
            DB::unprepared("
                ALTER TABLE $table ENABLE ROW LEVEL SECURITY;
                CREATE POLICY own_shop ON $table USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            ");
        }
        ChangeFunction::text('start_bill()', self::START_BILL, self::START_TOP_UP);
        ChangeFunction::text('settle_bill(bigint)', self::SETTLE_BILL, self::SETTLE_TOP_UP);
        ChangeFunction::text('wake_designs()', self::WAKE, self::WAKE_AND_PAY_BACK);
    }

    public function down(): void
    {
        if (DB::table('wallet_moves')->whereIn('kind', ['paid_in', 'gift'])->exists() || DB::table('bills')->where('what', 'balance')->exists()) {
            throw new RuntimeException('Shops have paid money in that the older version does not know.');
        }

        ChangeFunction::text('wake_designs()', self::WAKE_AND_PAY_BACK, self::WAKE);
        ChangeFunction::text('settle_bill(bigint)', self::SETTLE_TOP_UP, self::SETTLE_BILL);
        ChangeFunction::text('start_bill()', self::START_TOP_UP, self::START_BILL);
        DB::unprepared("
            DROP TRIGGER pay ON sent_messages;
            DROP TRIGGER pay_dropped ON sent_messages;
            DROP FUNCTION pay_back_dropped(), open_wallet(), pay_for_message(), pay_for_wish(bigint, integer), settle_wish(bigint, integer), wallet_left(), start_money(bigint),
                pay_back(bigint, bigint, bigint, integer), move_money(bigint, text, bigint, text, integer, integer, bigint, bigint, bigint, bigint), use_price(text);
            DROP TABLE start_given, wallet_moves, wallets, top_up_choices, use_prices;
            ALTER TABLE sent_messages DROP CONSTRAINT messages_of_shop;
            ALTER TABLE bills DROP CONSTRAINT bills_paid;
            ALTER TABLE bills DROP COLUMN what;
            ALTER TABLE bills ALTER COLUMN plan SET NOT NULL;
            ALTER TABLE bills ADD CONSTRAINT bills_paid CHECK (state IN ('open','paid') AND (state = 'paid') = (num_nonnulls(number, to_name, from_day, until_day, try_id, paid_at) = 6));
        ");
    }
};
