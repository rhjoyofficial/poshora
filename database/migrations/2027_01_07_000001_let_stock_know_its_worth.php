<?php

use App\Support\OlderVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The stock book remembers what a piece was worth when it left, so a sale keeps its own cost. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE stock_moves ADD COLUMN total_cost bigint, ADD COLUMN worth numeric(16,4);
            ALTER TABLE stock_moves ADD CONSTRAINT moves_total CHECK (total_cost IS NULL OR (kind IN ('bought','sent_back') OR kind = 'returned' AND change > 0) AND total_cost BETWEEN 0 AND 100000000000000);
            ALTER TABLE stock_moves DROP CONSTRAINT moves_kind;
            ALTER TABLE stock_moves ADD CONSTRAINT moves_kind CHECK (CASE kind
                WHEN 'opening'   THEN change >= 0
                WHEN 'bought'    THEN change > 0 AND (unit_cost IS NULL OR total_cost IS NULL)
                WHEN 'sold'      THEN change < 0 AND unit_cost IS NULL
                WHEN 'returned'  THEN change >= 0 AND unit_cost IS NULL
                WHEN 'damaged'   THEN change < 0 AND unit_cost IS NULL
                WHEN 'lost'      THEN change < 0 AND unit_cost IS NULL
                WHEN 'corrected' THEN unit_cost IS NULL
                WHEN 'cost'      THEN change = 0 AND unit_cost IS NOT NULL AND (ref_type IS NULL OR ref_type = 'cost')
                WHEN 'sent_back' THEN change < 0 AND unit_cost IS NULL AND total_cost IS NOT NULL
                ELSE false END);

            UPDATE stock_moves m SET worth = l.unit_cost FROM stock_levels l
             WHERE l.variant_id = m.variant_id AND l.unit_cost IS NOT NULL AND m.kind NOT IN ('opening','bought','cost');

            CREATE INDEX moves_no_worth ON stock_moves (shop_id, variant_id) WHERE worth IS NULL AND kind NOT IN ('opening','bought','sent_back','cost');

            -- What one piece is worth after a move, on average.
            CREATE OR REPLACE FUNCTION next_cost(on_hand bigint, cost numeric, kind text, change bigint, one bigint, whole bigint) RETURNS numeric
                LANGUAGE sql IMMUTABLE SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT CASE
                    WHEN whole IS NOT NULL THEN CASE WHEN cost IS NULL OR on_hand <= 0 THEN round(whole::numeric / change, 4) ELSE round((on_hand * cost + whole) / (on_hand + change), 4) END
                    WHEN one IS NULL THEN cost
                    WHEN kind = 'cost' OR cost IS NULL OR on_hand <= 0 THEN one
                    ELSE round((on_hand * cost + change * one) / (on_hand + change), 4) END $$;

            -- Reads the book of one size again from its first line. A purchase counts without what
            -- went back, and a first price that was put right counts from where the wrong one stood.
            -- So a mistake leaves nothing behind, also not in what was sold in between.
            -- Pieces that left before they were there take the price of the next goods that came.
            CREATE OR REPLACE FUNCTION price_again() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$
                DECLARE m record; cost numeric; before numeric; on_hand bigint := 0; pieces bigint; whole bigint;
                        -- Lines with pieces that were not there: which, how many are open, what one was taken for.
                        ids bigint[] := '{}'; open bigint[] := '{}'; guess numeric[] := '{}'; f integer := 1; price numeric; take bigint; own bigint[]; i integer;
                BEGIN
                    IF NEW.kind = 'cost' AND NOT EXISTS (SELECT 1 FROM public.stock_moves w
                        WHERE w.id = NEW.ref_id AND w.shop_id = NEW.shop_id AND w.variant_id = NEW.variant_id AND w.kind = 'cost' AND w.ref_type IS NULL) THEN
                        RAISE EXCEPTION 'No such price to put right' USING ERRCODE = 'PS006';
                    END IF;
                    IF NEW.kind = 'sent_back' AND NOT EXISTS (SELECT 1 FROM public.stock_moves w
                        WHERE w.shop_id = NEW.shop_id AND w.variant_id = NEW.variant_id AND w.kind = 'bought' AND w.ref_type = 'purchase' AND w.ref_type = NEW.ref_type AND w.ref_id = NEW.ref_id) THEN
                        RAISE EXCEPTION 'No such purchase to send back' USING ERRCODE = 'PS006';
                    END IF;
                    -- Never more pieces, and never more money, than came with the purchase.
                    IF NEW.kind = 'sent_back' AND (SELECT sum(w.change) < 0 OR sum(CASE w.kind WHEN 'bought' THEN w.total_cost ELSE -w.total_cost END) < 0 FROM public.stock_moves w
                        WHERE w.shop_id = NEW.shop_id AND w.variant_id = NEW.variant_id AND w.kind IN ('bought','sent_back') AND w.ref_type = 'purchase' AND w.ref_id = NEW.ref_id) THEN
                        RAISE EXCEPTION 'More goes back than came' USING ERRCODE = 'PS006';
                    END IF;
                    FOR m IN
                        SELECT s.id, s.kind, s.change, s.total_cost, s.worth, s.ref_type, s.ref_id, coalesce(g.pieces, 0) AS gone, coalesce(g.whole, 0) AS gone_cost,
                               coalesce((SELECT c.unit_cost FROM public.stock_moves c WHERE s.kind = 'cost' AND c.variant_id = s.variant_id AND c.kind = 'cost'
                                            AND c.ref_type = 'cost' AND c.ref_id = s.id ORDER BY c.id DESC LIMIT 1), s.unit_cost) AS unit_cost
                          FROM public.stock_moves s
                          LEFT JOIN (SELECT b.ref_id, sum(-b.change) AS pieces, sum(b.total_cost) AS whole FROM public.stock_moves b
                                      WHERE b.shop_id = NEW.shop_id AND b.variant_id = NEW.variant_id AND b.kind = 'sent_back' AND b.ref_type = 'purchase' GROUP BY b.ref_id) g
                            ON s.kind = 'bought' AND s.ref_type = 'purchase' AND g.ref_id = s.ref_id
                         WHERE s.shop_id = NEW.shop_id AND s.variant_id = NEW.variant_id AND s.kind <> 'sent_back' AND NOT (s.kind = 'cost' AND s.ref_type IS NOT NULL)
                         ORDER BY s.id
                    LOOP
                        before := cost;
                        pieces := m.change - m.gone;
                        whole := m.total_cost - m.gone_cost;
                        CONTINUE WHEN m.kind = 'bought' AND pieces <= 0;
                        -- What came back from a buyer is worth what it is worth in the sale now.
                        IF m.kind = 'returned' AND m.ref_type = 'order' AND pieces > 0 THEN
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
                        END IF;
                        cost := public.next_cost(on_hand, cost, m.kind, pieces, m.unit_cost, whole);
                        IF before IS NULL AND cost IS NOT NULL THEN
                            UPDATE public.stock_moves s SET worth = cost
                             WHERE s.shop_id = NEW.shop_id AND s.variant_id = NEW.variant_id AND s.id < m.id AND s.kind NOT IN ('opening','bought','sent_back','cost') AND s.worth IS DISTINCT FROM cost;
                            UPDATE public.stock_moves s SET total_cost = round(cost * s.change)
                             WHERE s.shop_id = NEW.shop_id AND s.variant_id = NEW.variant_id AND s.id < m.id AND s.kind = 'returned' AND s.ref_type = 'order';
                            guess := array_fill(cost, ARRAY[cardinality(ids)]);
                        END IF;
                        IF before IS NOT NULL AND m.kind NOT IN ('opening','bought','cost') AND m.worth IS DISTINCT FROM before THEN
                            UPDATE public.stock_moves s SET worth = before WHERE s.id = m.id;
                        END IF;
                        IF pieces < 0 AND on_hand + pieces < 0 THEN
                            ids := ids || m.id; open := open || least(-pieces, -(on_hand + pieces)); guess := guess || before;
                        ELSIF pieces > 0 AND on_hand < 0 THEN
                            price := round(coalesce(whole::numeric / pieces, m.unit_cost), 4);
                            WHILE pieces > 0 AND f <= cardinality(ids) LOOP
                                take := least(pieces, open[f]);
                                IF price IS NOT NULL THEN
                                    UPDATE public.stock_moves s SET worth = s.worth + take * (price - guess[f]) / -s.change WHERE s.id = ids[f];
                                END IF;
                                open[f] := open[f] - take; pieces := pieces - take; on_hand := on_hand + take;
                                IF open[f] = 0 THEN f := f + 1; END IF;
                            END LOOP;
                        END IF;
                        on_hand := on_hand + pieces;
                    END LOOP;
                    IF cost IS NULL THEN
                        UPDATE public.stock_moves s SET worth = NULL WHERE s.shop_id = NEW.shop_id AND s.variant_id = NEW.variant_id AND s.worth IS NOT NULL;
                    END IF;
                    UPDATE public.stock_levels l SET unit_cost = cost WHERE l.shop_id = NEW.shop_id AND l.variant_id = NEW.variant_id;
                    RETURN NULL;
                END $$;
            CREATE TRIGGER price_again AFTER INSERT ON stock_moves FOR EACH ROW
                WHEN (NEW.kind = 'sent_back' OR NEW.kind = 'cost' AND NEW.ref_type = 'cost' OR NEW.change > 0 AND NEW.left_after < NEW.change) EXECUTE FUNCTION price_again();
            REVOKE ALL ON FUNCTION next_cost(bigint, numeric, text, bigint, bigint, bigint), price_again() FROM PUBLIC;

            CREATE OR REPLACE FUNCTION apply_stock_move() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$
                DECLARE level public.stock_levels; cost numeric;
                BEGIN
                    -- The lock makes moves of one variant wait for each other.
                    SELECT * INTO level FROM public.stock_levels l
                     WHERE l.variant_id = NEW.variant_id AND l.shop_id = public.current_shop() AND l.shop_id = NEW.shop_id
                       FOR UPDATE;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'No such variant in this shop' USING ERRCODE = 'PS404';
                    END IF;
                    IF NEW.seen IS NOT NULL AND NEW.seen <> level.on_hand THEN
                        RAISE EXCEPTION 'The stock changed while counting' USING ERRCODE = 'PS002';
                    END IF;
                    IF NEW.change < 0 AND level.on_hand + NEW.change < 0
                       AND NOT (SELECT v.sell_without_stock FROM public.variants v WHERE v.id = NEW.variant_id) THEN
                        RAISE EXCEPTION 'Not enough stock' USING ERRCODE = 'PS001';
                    END IF;
                    -- What goes back to the supplier has to be there and free, whatever the shop allows.
                    IF NEW.kind = 'sent_back' AND level.on_hand - level.held + NEW.change < 0 THEN
                        RAISE EXCEPTION 'Not enough free stock' USING ERRCODE = 'PS001';
                    END IF;
                    IF NEW.hold_id IS NOT NULL THEN
                        -- Pieces kept for an order leave through their own hold: the
                        -- whole of it, and once. That takes nothing from the others.
                        IF NOT EXISTS (SELECT 1 FROM public.stock_holds h
                             WHERE h.id = NEW.hold_id AND h.shop_id = NEW.shop_id AND h.variant_id = NEW.variant_id
                               AND h.ref_type = NEW.ref_type AND h.ref_id = NEW.ref_id
                               AND h.state = 'used' AND h.quantity = -NEW.change) THEN
                            RAISE EXCEPTION 'The sale does not fit its hold' USING ERRCODE = 'PS003';
                        END IF;
                    -- Any other sale takes free pieces only, whatever name it carries.
                    -- Broken or lost ones are gone all the same, so those may be written down.
                    ELSIF NEW.kind = 'sold' AND level.on_hand - level.held + NEW.change < 0
                       AND NOT (SELECT v.sell_without_stock FROM public.variants v WHERE v.id = NEW.variant_id) THEN
                        RAISE EXCEPTION 'Not enough free stock' USING ERRCODE = 'PS001';
                    END IF;

                    -- What went back to a supplier and a first price put right are reckoned after this line stands, by price_again.
                    cost := CASE WHEN NEW.kind = 'sent_back' OR NEW.kind = 'cost' AND NEW.ref_type = 'cost' THEN level.unit_cost
                        ELSE public.next_cost(level.on_hand, level.unit_cost, NEW.kind, NEW.change, NEW.unit_cost, NEW.total_cost) END;
                    UPDATE public.stock_levels l
                       SET on_hand = l.on_hand + NEW.change, unit_cost = cost,
                           counted = l.counted OR NEW.kind = 'opening' OR NEW.seen IS NOT NULL
                     WHERE l.variant_id = NEW.variant_id;

                    -- What one piece was worth when it moved. Never taken from the website.
                    NEW.worth := CASE WHEN NEW.kind IN ('opening','bought','sent_back','cost') THEN NULL ELSE level.unit_cost END;
                    -- The first price that is known counts for what left before it, too.
                    IF level.unit_cost IS NULL AND cost IS NOT NULL THEN
                        UPDATE public.stock_moves m SET worth = cost,
                               total_cost = CASE WHEN m.kind = 'returned' AND m.ref_type = 'order' THEN round(cost * m.change) ELSE m.total_cost END
                         WHERE m.shop_id = NEW.shop_id AND m.variant_id = NEW.variant_id AND m.worth IS NULL
                           AND m.kind NOT IN ('opening','bought','sent_back','cost');
                    END IF;

                    -- A new number, taken under the lock. The first one was given before
                    -- it, so two moves at once could stand in the wrong order.
                    NEW.id := nextval('public.stock_moves_id_seq');
                    NEW.left_after := level.on_hand + NEW.change;
                    NEW.user_id := public.current_person();
                    -- The real moment, not the start of the transaction, so the
                    -- times follow the order of the lines.
                    NEW.created_at := clock_timestamp();
                    RETURN NEW;
                END $$;
        SQL);
    }

    public function down(): void
    {
        OlderVersion::refuseIfProfit();

        DB::unprepared(<<<'SQL'
            ALTER TABLE stock_moves DROP CONSTRAINT moves_kind;
            ALTER TABLE stock_moves ADD CONSTRAINT moves_kind CHECK (CASE kind
                WHEN 'opening'   THEN change >= 0
                WHEN 'bought'    THEN change > 0
                WHEN 'sold'      THEN change < 0 AND unit_cost IS NULL
                WHEN 'returned'  THEN change >= 0 AND unit_cost IS NULL
                WHEN 'damaged'   THEN change < 0 AND unit_cost IS NULL
                WHEN 'lost'      THEN change < 0 AND unit_cost IS NULL
                WHEN 'corrected' THEN unit_cost IS NULL
                WHEN 'cost'      THEN change = 0 AND unit_cost IS NOT NULL
                ELSE false END);

            CREATE OR REPLACE FUNCTION apply_stock_move() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$
                DECLARE level public.stock_levels; cost numeric;
                BEGIN
                    -- The lock makes moves of one variant wait for each other.
                    SELECT * INTO level FROM public.stock_levels l
                     WHERE l.variant_id = NEW.variant_id AND l.shop_id = public.current_shop() AND l.shop_id = NEW.shop_id
                       FOR UPDATE;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'No such variant in this shop' USING ERRCODE = 'PS404';
                    END IF;
                    IF NEW.seen IS NOT NULL AND NEW.seen <> level.on_hand THEN
                        RAISE EXCEPTION 'The stock changed while counting' USING ERRCODE = 'PS002';
                    END IF;
                    IF NEW.change < 0 AND level.on_hand + NEW.change < 0
                       AND NOT (SELECT v.sell_without_stock FROM public.variants v WHERE v.id = NEW.variant_id) THEN
                        RAISE EXCEPTION 'Not enough stock' USING ERRCODE = 'PS001';
                    END IF;
                    IF NEW.hold_id IS NOT NULL THEN
                        -- Pieces kept for an order leave through their own hold: the
                        -- whole of it, and once. That takes nothing from the others.
                        IF NOT EXISTS (SELECT 1 FROM public.stock_holds h
                             WHERE h.id = NEW.hold_id AND h.shop_id = NEW.shop_id AND h.variant_id = NEW.variant_id
                               AND h.ref_type = NEW.ref_type AND h.ref_id = NEW.ref_id
                               AND h.state = 'used' AND h.quantity = -NEW.change) THEN
                            RAISE EXCEPTION 'The sale does not fit its hold' USING ERRCODE = 'PS003';
                        END IF;
                    -- Any other sale takes free pieces only, whatever name it carries.
                    -- Broken or lost ones are gone all the same, so those may be written down.
                    ELSIF NEW.kind = 'sold' AND level.on_hand - level.held + NEW.change < 0
                       AND NOT (SELECT v.sell_without_stock FROM public.variants v WHERE v.id = NEW.variant_id) THEN
                        RAISE EXCEPTION 'Not enough free stock' USING ERRCODE = 'PS001';
                    END IF;

                    cost := CASE
                        WHEN NEW.unit_cost IS NULL THEN level.unit_cost
                        WHEN NEW.kind = 'cost' OR level.unit_cost IS NULL OR level.on_hand <= 0 THEN NEW.unit_cost
                        ELSE round((level.on_hand * level.unit_cost + NEW.change * NEW.unit_cost) / (level.on_hand + NEW.change), 4)
                    END;
                    UPDATE public.stock_levels l
                       SET on_hand = l.on_hand + NEW.change, unit_cost = cost,
                           counted = l.counted OR NEW.kind = 'opening' OR NEW.seen IS NOT NULL
                     WHERE l.variant_id = NEW.variant_id;

                    -- A new number, taken under the lock. The first one was given before
                    -- it, so two moves at once could stand in the wrong order.
                    NEW.id := nextval('public.stock_moves_id_seq');
                    NEW.left_after := level.on_hand + NEW.change;
                    NEW.user_id := public.current_person();
                    -- The real moment, not the start of the transaction, so the
                    -- times follow the order of the lines.
                    NEW.created_at := clock_timestamp();
                    RETURN NEW;
                END $$;
            DROP TRIGGER price_again ON stock_moves;
            DROP FUNCTION price_again(), next_cost(bigint, numeric, text, bigint, bigint, bigint);
            DROP INDEX moves_no_worth;
            ALTER TABLE stock_moves DROP COLUMN total_cost, DROP COLUMN worth;
        SQL);
    }
};
