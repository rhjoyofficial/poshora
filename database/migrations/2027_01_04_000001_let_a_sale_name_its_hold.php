<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** A sale of kept pieces names the hold it uses, so nothing is left over and nothing older counts. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE stock_holds ADD CONSTRAINT holds_shop_id UNIQUE (shop_id, id);
            ALTER TABLE stock_moves ADD COLUMN hold_id bigint;
            ALTER TABLE stock_moves ADD CONSTRAINT moves_hold_fk FOREIGN KEY (shop_id, hold_id) REFERENCES stock_holds (shop_id, id);
            CREATE UNIQUE INDEX moves_hold_once ON stock_moves (hold_id) WHERE hold_id IS NOT NULL;

            -- Lines from before: each used hold finds its own sale, in the order they were written.
            UPDATE stock_moves m SET hold_id = h.id
              FROM (SELECT id, shop_id, variant_id, ref_type, ref_id, quantity,
                           row_number() OVER (PARTITION BY shop_id, variant_id, ref_type, ref_id, quantity ORDER BY id) AS place
                      FROM stock_holds WHERE state = 'used') h
              JOIN (SELECT id, shop_id, variant_id, ref_type, ref_id, change,
                           row_number() OVER (PARTITION BY shop_id, variant_id, ref_type, ref_id, change ORDER BY id) AS place
                      FROM stock_moves WHERE kind = 'sold' AND ref_type IS NOT NULL) s
                ON (s.shop_id, s.variant_id, s.ref_type, s.ref_id, s.place) = (h.shop_id, h.variant_id, h.ref_type, h.ref_id, h.place)
               AND s.change = -h.quantity
             WHERE m.id = s.id;

            ALTER TABLE stock_moves ADD CONSTRAINT moves_hold_is_a_sale CHECK (hold_id IS NULL OR kind = 'sold');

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

            -- Looked at when the work is finished: what a hold kept has really left.
            CREATE OR REPLACE FUNCTION used_hold_was_sold() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF NOT EXISTS (SELECT 1 FROM public.stock_moves m WHERE m.hold_id = NEW.id) THEN
                        RAISE EXCEPTION 'A used hold has no sale' USING ERRCODE = 'PS003';
                    END IF;
                    RETURN NULL;
                END $$;
            CREATE CONSTRAINT TRIGGER was_sold AFTER UPDATE ON stock_holds DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW WHEN (NEW.state = 'used') EXECUTE FUNCTION used_hold_was_sold();
            REVOKE ALL ON FUNCTION used_hold_was_sold() FROM PUBLIC;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER was_sold ON stock_holds;
            DROP FUNCTION used_hold_was_sold();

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
                    -- Pieces kept for an order are not sold to somebody else. Broken or
                    -- lost ones are gone all the same, so those may be written down.
                    -- An order that sends its own kept pieces takes nothing from the others.
                    IF NEW.kind = 'sold' AND level.on_hand - level.held + NEW.change < 0
                       AND NOT (SELECT v.sell_without_stock FROM public.variants v WHERE v.id = NEW.variant_id)
                       AND NOT coalesce(
                           (SELECT sum(h.quantity) FROM public.stock_holds h
                             WHERE h.shop_id = NEW.shop_id AND h.ref_type = NEW.ref_type AND h.ref_id = NEW.ref_id
                               AND h.variant_id = NEW.variant_id AND h.state = 'used')
                           + coalesce((SELECT sum(m.change) FROM public.stock_moves m
                             WHERE m.shop_id = NEW.shop_id AND m.ref_type = NEW.ref_type AND m.ref_id = NEW.ref_id
                               AND m.variant_id = NEW.variant_id AND m.kind = 'sold'), 0)
                           + NEW.change >= 0, false) THEN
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

            ALTER TABLE stock_moves DROP COLUMN hold_id;
            ALTER TABLE stock_holds DROP CONSTRAINT holds_shop_id;
        SQL);
    }
};
