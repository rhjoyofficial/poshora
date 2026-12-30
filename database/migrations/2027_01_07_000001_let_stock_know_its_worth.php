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
            ALTER TABLE stock_moves ADD CONSTRAINT moves_total CHECK (total_cost IS NULL OR (kind IN ('bought','sent_back') AND total_cost BETWEEN 0 AND 100000000000000));
            ALTER TABLE stock_moves DROP CONSTRAINT moves_kind;
            ALTER TABLE stock_moves ADD CONSTRAINT moves_kind CHECK (CASE kind
                WHEN 'opening'   THEN change >= 0
                WHEN 'bought'    THEN change > 0 AND (unit_cost IS NULL OR total_cost IS NULL)
                WHEN 'sold'      THEN change < 0 AND unit_cost IS NULL
                WHEN 'returned'  THEN change >= 0 AND unit_cost IS NULL
                WHEN 'damaged'   THEN change < 0 AND unit_cost IS NULL
                WHEN 'lost'      THEN change < 0 AND unit_cost IS NULL
                WHEN 'corrected' THEN unit_cost IS NULL
                WHEN 'cost'      THEN change = 0 AND unit_cost IS NOT NULL
                WHEN 'sent_back' THEN change < 0 AND unit_cost IS NULL AND total_cost IS NOT NULL
                ELSE false END);

            UPDATE stock_moves m SET worth = l.unit_cost FROM stock_levels l
             WHERE l.variant_id = m.variant_id AND l.unit_cost IS NOT NULL AND m.kind NOT IN ('opening','bought','cost');

            CREATE INDEX moves_no_worth ON stock_moves (shop_id, variant_id) WHERE worth IS NULL AND kind NOT IN ('opening','bought','sent_back','cost');

            CREATE OR REPLACE FUNCTION apply_stock_move() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$
                DECLARE level public.stock_levels; cost numeric; stays integer;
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

                    stays := level.on_hand + NEW.change;
                    cost := CASE
                        WHEN NEW.kind = 'sent_back' THEN CASE
                            -- They leave at the price they came for, so the others keep theirs.
                            WHEN stays > 0 AND level.on_hand * level.unit_cost >= NEW.total_cost
                                THEN round((level.on_hand * level.unit_cost - NEW.total_cost) / stays, 4)
                            ELSE level.unit_cost END
                        WHEN NEW.total_cost IS NOT NULL THEN CASE
                            WHEN level.unit_cost IS NULL OR level.on_hand <= 0 THEN round(NEW.total_cost::numeric / NEW.change, 4)
                            ELSE round((level.on_hand * level.unit_cost + NEW.total_cost) / stays, 4) END
                        WHEN NEW.unit_cost IS NULL THEN level.unit_cost
                        WHEN NEW.kind = 'cost' OR level.unit_cost IS NULL OR level.on_hand <= 0 THEN NEW.unit_cost
                        ELSE round((level.on_hand * level.unit_cost + NEW.change * NEW.unit_cost) / (level.on_hand + NEW.change), 4)
                    END;
                    UPDATE public.stock_levels l
                       SET on_hand = l.on_hand + NEW.change, unit_cost = cost,
                           counted = l.counted OR NEW.kind = 'opening' OR NEW.seen IS NOT NULL
                     WHERE l.variant_id = NEW.variant_id;

                    -- What one piece was worth when it moved. Never taken from the website.
                    NEW.worth := CASE WHEN NEW.kind IN ('opening','bought','sent_back','cost') THEN NULL ELSE level.unit_cost END;
                    -- The first price that is known counts for what left before it, too.
                    IF level.unit_cost IS NULL AND cost IS NOT NULL THEN
                        UPDATE public.stock_moves m SET worth = cost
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
            DROP INDEX moves_no_worth;
            ALTER TABLE stock_moves DROP COLUMN total_cost, DROP COLUMN worth;
        SQL);
    }
};
