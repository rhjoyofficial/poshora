<?php

use App\Support\OlderVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CHANGES = [
        [
            'add_return_request',
            'LEFT JOIN (SELECT l.variant_id::text AS id, sum(l.quantity) AS sold FROM public.order_lines l WHERE l.order_id = NEW.order_id GROUP BY 1) s ON s.id = p.key',
            'LEFT JOIN (SELECT k.id, k.kept AS sold FROM public.pieces_kept(NEW.order_id) k) s ON s.id = p.key',
        ],
        // The code of a product that is only kept for the books is free for a new one.
        [
            'empty_from_bin',
            "UPDATE public.products p SET binned_at = least(p.binned_at, now() - interval '31 days') WHERE p.id = which;",
            "UPDATE public.products p SET binned_at = least(p.binned_at, now() - interval '31 days') WHERE p.id = which;\n                        UPDATE public.variants v SET sku = NULL WHERE v.product_id = which AND v.sku IS NOT NULL;",
        ],
        [
            'forget_binned',
            '-- Not locked here: each one',
            "UPDATE public.variants v SET sku = NULL FROM public.products p WHERE p.id = v.product_id AND v.sku IS NOT NULL AND p.binned_at <= now() - interval '30 days';\n                    -- Not locked here: each one",
        ],
        ['price_again', 'own bigint[]; i integer;', 'own bigint[]; i integer; own_worth numeric; waiting bigint; waiting_worth numeric; sale_worth numeric; sale_pieces bigint;'],
        ['price_again', self::WHOLE, self::PART],
    ];

    /** Until now a parcel came back as a whole. */
    private const WHOLE = <<<'SQL'
                            whole := NULL;
                            IF before IS NOT NULL THEN
                                SELECT round(sum(-z.change * z.worth) / sum(-z.change) * pieces) INTO whole FROM public.stock_moves z
                                 WHERE z.shop_id = NEW.shop_id AND z.ref_type = 'order' AND z.ref_id = m.ref_id AND z.variant_id = NEW.variant_id AND z.kind = 'sold';
                            END IF;
                            IF whole IS DISTINCT FROM m.total_cost THEN
                                UPDATE public.stock_moves s SET total_cost = whole WHERE s.id = m.id;
                            END IF;
                            -- An order that was sold before its goods were there takes its own pieces back first, at
                            -- what they were taken for. After that nothing can change the worth of that sale any more.
                            IF on_hand < 0 THEN
                                SELECT array_agg(z.id) INTO own FROM public.stock_moves z
                                 WHERE z.shop_id = NEW.shop_id AND z.ref_type = 'order' AND z.ref_id = m.ref_id AND z.variant_id = NEW.variant_id AND z.kind = 'sold';
                                FOR i IN f..cardinality(ids) LOOP
                                    CONTINUE WHEN NOT ids[i] = ANY (own);
                                    take := least(pieces, open[i]);
                                    -- Greatest passes over nothing, and a price that nobody knows must not become 0.
                                    IF whole IS NOT NULL THEN whole := greatest(whole - round(take * guess[i]), 0); END IF;
                                    open[i] := open[i] - take; pieces := pieces - take; on_hand := on_hand + take;
                                END LOOP;
                                CONTINUE WHEN pieces = 0;
                            END IF;
        SQL;

    /** The pieces that were never there go back first, at what they were taken for. Only the rest is worth what was paid for the sale. */
    private const PART = <<<'SQL'
                            whole := NULL; own_worth := 0; waiting := 0; waiting_worth := 0;
                            SELECT array_agg(z.id), sum(-z.change * z.worth), sum(-z.change) INTO own, sale_worth, sale_pieces FROM public.stock_moves z
                             WHERE z.shop_id = NEW.shop_id AND z.ref_type = 'order' AND z.ref_id = m.ref_id AND z.variant_id = NEW.variant_id AND z.kind = 'sold';
                            IF on_hand < 0 THEN
                                FOR i IN f..cardinality(ids) LOOP
                                    CONTINUE WHEN NOT ids[i] = ANY (own);
                                    waiting := waiting + open[i]; waiting_worth := waiting_worth + open[i] * guess[i];
                                    take := least(pieces, open[i]);
                                    own_worth := own_worth + take * guess[i];
                                    open[i] := open[i] - take; pieces := pieces - take; on_hand := on_hand + take;
                                END LOOP;
                            END IF;
                            IF before IS NOT NULL THEN
                                whole := CASE WHEN pieces = 0 THEN 0 ELSE greatest(round((sale_worth - waiting_worth) / (sale_pieces - waiting) * pieces), 0) END;
                            END IF;
                            IF whole + round(own_worth) IS DISTINCT FROM m.total_cost THEN
                                UPDATE public.stock_moves s SET total_cost = whole + round(own_worth) WHERE s.id = m.id;
                            END IF;
                            CONTINUE WHEN pieces = 0;
        SQL;

    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // Variant id => pieces that the buyer gave back at the door. Null: the parcel went one way as a whole.
            $table->jsonb('came_back')->nullable();
            // What the rider took for the rest. It is what the courier owes, whatever happens to an advance.
            $table->bigInteger('took')->nullable();
            // So much less was brought than agreed. "total" is what the order brought in the end: paid and took.
            $table->bigInteger('untaken')->default(0);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE orders DROP CONSTRAINT orders_money, DROP CONSTRAINT orders_asked;
            ALTER TABLE orders ADD CONSTRAINT orders_money CHECK (subtotal >= 0 AND delivery BETWEEN 0 AND 1000000 AND discount >= 0 AND lowered >= 0
                AND discount + lowered <= subtotal AND untaken >= 0 AND total >= 0 AND total = subtotal - discount - lowered + delivery - untaken);
            ALTER TABLE orders ADD CONSTRAINT orders_asked CHECK (asked_advance >= 0 AND asked_advance <= total + untaken);
            ALTER TABLE orders ADD CONSTRAINT orders_came_back CHECK (came_back IS NULL AND took IS NULL AND untaken = 0
                OR came_back IS NOT NULL AND took >= 0 AND total = paid + took AND state = 'delivered');
            CREATE INDEX orders_came_back ON orders (shop_id, ended_at) WHERE came_back IS NOT NULL;

            ALTER TABLE shop_fronts DROP CONSTRAINT fronts_marks;
            ALTER TABLE shop_fronts ADD CONSTRAINT fronts_marks CHECK (jsonb_typeof(marks) = 'array' AND marks <@ '["no_answer","busy","hold","coming_back","missing","part"]'::jsonb);

            -- Goods and money of a part change together, once, and go back together. Its name comes first in the
            -- alphabet, so the other rules of an order see what it leaves.
            CREATE OR REPLACE FUNCTION a_part_of_order() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF OLD.came_back IS NULL THEN
                        IF NEW.came_back IS NULL OR NEW.state <> 'delivered' OR OLD.state NOT IN ('sent','delivered') THEN
                            RAISE EXCEPTION 'Only a parcel at the door can be taken in part' USING ERRCODE = 'PS006';
                        END IF;
                        IF jsonb_typeof(NEW.came_back) <> 'object' OR NEW.came_back = '{}'::jsonb OR EXISTS (
                            SELECT 1 FROM jsonb_each(NEW.came_back) b
                              LEFT JOIN public.order_lines l ON l.order_id = NEW.id AND l.variant_id::text = b.key
                             WHERE l.id IS NULL OR CASE WHEN b.value::text ~ '^[1-9][0-9]{0,6}$' THEN b.value::text::int > l.quantity ELSE true END
                        ) OR (SELECT sum((b.value)::numeric) FROM jsonb_each(NEW.came_back) b) >= (SELECT sum(l.quantity) FROM public.order_lines l WHERE l.order_id = NEW.id) THEN
                            RAISE EXCEPTION 'These are not a part of the pieces' USING ERRCODE = 'PS009';
                        END IF;
                        NEW.total := NEW.paid + NEW.took;
                        NEW.untaken := OLD.total - NEW.total;
                        NEW.ended_at := clock_timestamp();
                        RETURN NEW;
                    END IF;

                    IF NEW.state = 'sent' THEN
                        IF EXISTS (SELECT 1 FROM public.return_checks r WHERE r.order_id = OLD.id) THEN
                            RAISE EXCEPTION 'What came back was already looked at' USING ERRCODE = 'PS010';
                        END IF;
                        NEW.came_back := NULL;
                        NEW.took := NULL;
                        NEW.untaken := 0;
                        NEW.total := OLD.total + OLD.untaken;
                        RETURN NEW;
                    END IF;
                    -- An advance that is given back afterwards was never earned.
                    IF NEW.state = 'delivered' AND (NEW.came_back, NEW.took, NEW.untaken, NEW.total) IS NOT DISTINCT FROM (OLD.came_back, OLD.took, OLD.untaken, OLD.total) THEN
                        NEW.total := NEW.paid + NEW.took;
                        NEW.untaken := OLD.total + OLD.untaken - NEW.total;
                        RETURN NEW;
                    END IF;
                    RAISE EXCEPTION 'What was taken in part is settled' USING ERRCODE = 'PS006';
                END $$;
            REVOKE ALL ON FUNCTION a_part_of_order() FROM PUBLIC;
            CREATE TRIGGER a_part BEFORE UPDATE ON orders FOR EACH ROW
                WHEN ((NEW.came_back, NEW.took, NEW.untaken) IS DISTINCT FROM (OLD.came_back, OLD.took, OLD.untaken) OR OLD.came_back IS NOT NULL AND (NEW.state, NEW.paid) IS DISTINCT FROM (OLD.state, OLD.paid))
                EXECUTE FUNCTION a_part_of_order();

            -- What the courier was told to take is the same before and after: it was only not taken.
            DROP TRIGGER parcel_keeps ON orders;
            CREATE TRIGGER parcel_keeps BEFORE UPDATE ON orders FOR EACH ROW
                WHEN ((NEW.name, NEW.phone, NEW.address, NEW.area, NEW.total + NEW.untaken, NEW.paid) IS DISTINCT FROM (OLD.name, OLD.phone, OLD.address, OLD.area, OLD.total + OLD.untaken, OLD.paid)
                      AND NEW.state NOT IN ('delivered','returned') OR NEW.state = 'cancelled' AND OLD.state <> 'cancelled')
                EXECUTE FUNCTION parcel_keeps_order();

            CREATE OR REPLACE FUNCTION add_return_check() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE o public.orders; sold bigint;
                BEGIN
                    SELECT * INTO o FROM public.orders x WHERE x.id = NEW.order_id AND x.shop_id = NEW.shop_id AND x.shop_id = public.current_shop() FOR UPDATE;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'No such order in this shop' USING ERRCODE = 'PS404';
                    END IF;
                    IF o.state <> 'returned' AND o.came_back IS NULL THEN
                        RAISE EXCEPTION 'Only what came back can be looked at' USING ERRCODE = 'PS006';
                    END IF;
                    IF o.came_back IS NULL THEN
                        SELECT sum(l.quantity) INTO sold FROM public.order_lines l WHERE l.order_id = NEW.order_id AND l.variant_id = NEW.variant_id;
                    ELSE
                        sold := (o.came_back->>NEW.variant_id::text)::bigint;
                    END IF;
                    IF sold IS DISTINCT FROM (NEW.good + NEW.damaged + NEW.missing + NEW.wrong)::bigint THEN
                        RAISE EXCEPTION 'Every piece needs one answer' USING ERRCODE = 'PS009';
                    END IF;
                    NEW.user_id := public.current_person();
                    NEW.created_at := clock_timestamp();
                    RETURN NEW;
                END $$;


            -- A buyer can ask only for what stayed.
            CREATE OR REPLACE FUNCTION pieces_kept(which bigint) RETURNS TABLE (id text, kept bigint)
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT l.variant_id::text, sum(l.quantity) - coalesce(max((o.came_back->>l.variant_id::text)::int), 0)
                        FROM public.order_lines l JOIN public.orders o ON o.id = l.order_id WHERE l.order_id = which AND l.shop_id = public.current_shop() GROUP BY 1 $$;
            REVOKE ALL ON FUNCTION pieces_kept(bigint) FROM PUBLIC;

            GRANT UPDATE (came_back, took) ON orders TO poshora_app;
        SQL);

        foreach (self::CHANGES as [$function, $before, $after]) {
            $this->change($function, $before, $after);
        }
    }

    public function down(): void
    {
        OlderVersion::refuseIfDailyTools();

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION add_return_check() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE o public.orders; sold bigint;
                BEGIN
                    SELECT * INTO o FROM public.orders x WHERE x.id = NEW.order_id AND x.shop_id = NEW.shop_id AND x.shop_id = public.current_shop() FOR UPDATE;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'No such order in this shop' USING ERRCODE = 'PS404';
                    END IF;
                    IF o.state <> 'returned' THEN
                        RAISE EXCEPTION 'Only what came back can be looked at' USING ERRCODE = 'PS006';
                    END IF;
                    SELECT sum(l.quantity) INTO sold FROM public.order_lines l WHERE l.order_id = NEW.order_id AND l.variant_id = NEW.variant_id;
                    IF sold IS DISTINCT FROM (NEW.good + NEW.damaged + NEW.missing + NEW.wrong)::bigint THEN
                        RAISE EXCEPTION 'Every piece needs one answer' USING ERRCODE = 'PS009';
                    END IF;
                    NEW.user_id := public.current_person();
                    NEW.created_at := clock_timestamp();
                    RETURN NEW;
                END $$;

            DROP TRIGGER parcel_keeps ON orders;
            CREATE TRIGGER parcel_keeps BEFORE UPDATE ON orders FOR EACH ROW
                WHEN ((NEW.name, NEW.phone, NEW.address, NEW.area, NEW.total, NEW.paid) IS DISTINCT FROM (OLD.name, OLD.phone, OLD.address, OLD.area, OLD.total, OLD.paid)
                      AND NEW.state NOT IN ('delivered','returned') OR NEW.state = 'cancelled' AND OLD.state <> 'cancelled')
                EXECUTE FUNCTION parcel_keeps_order();
            DROP TRIGGER a_part ON orders;
            DROP FUNCTION a_part_of_order();
            UPDATE shop_fronts SET marks = marks - 'part' WHERE marks @> '["part"]';
            ALTER TABLE shop_fronts DROP CONSTRAINT fronts_marks;
            ALTER TABLE shop_fronts ADD CONSTRAINT fronts_marks CHECK (jsonb_typeof(marks) = 'array' AND marks <@ '["no_answer","busy","hold","coming_back","missing"]'::jsonb);
            ALTER TABLE orders DROP CONSTRAINT orders_money, DROP CONSTRAINT orders_asked;
            ALTER TABLE orders DROP COLUMN came_back, DROP COLUMN took, DROP COLUMN untaken;
            ALTER TABLE orders ADD CONSTRAINT orders_money CHECK (subtotal >= 0 AND delivery BETWEEN 0 AND 1000000 AND discount >= 0 AND lowered >= 0
                AND discount + lowered <= subtotal AND total = subtotal - discount - lowered + delivery);
            ALTER TABLE orders ADD CONSTRAINT orders_asked CHECK (asked_advance >= 0 AND asked_advance <= total);
        SQL);

        foreach (array_reverse(self::CHANGES) as [$function, $before, $after]) {
            $this->change($function, $after, $before);
        }
        DB::unprepared('DROP FUNCTION pieces_kept(bigint);');
    }

    /** Puts another piece into a long function and leaves the rest of it as it is. */
    private function change(string $function, string $before, string $after): void
    {
        $now = (string) DB::selectOne('select pg_get_functiondef(?::regproc) as text', [$function])->text;
        if (substr_count($now, $before) !== 1) {
            throw new RuntimeException("$function is not as expected, so nothing was changed.");
        }
        DB::unprepared(str_replace($before, $after, $now)); // @phpstan-ignore argument.type (our own function, read back from the database)
    }
};
