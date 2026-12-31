<?php

use App\Support\OlderVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // Variant id => pieces that the buyer gave back at the door. Null: the parcel went one way as a whole.
            $table->jsonb('came_back')->nullable();
            // So much less was taken than agreed. "total" is what the order brought in the end.
            $table->bigInteger('untaken')->default(0);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE orders DROP CONSTRAINT orders_money, DROP CONSTRAINT orders_asked;
            ALTER TABLE orders ADD CONSTRAINT orders_money CHECK (subtotal >= 0 AND delivery BETWEEN 0 AND 1000000 AND discount >= 0 AND lowered >= 0
                AND discount + lowered <= subtotal AND untaken >= 0 AND total >= 0 AND total = subtotal - discount - lowered + delivery - untaken);
            ALTER TABLE orders ADD CONSTRAINT orders_asked CHECK (asked_advance >= 0 AND asked_advance <= total + untaken);
            ALTER TABLE orders ADD CONSTRAINT orders_came_back CHECK (came_back IS NULL AND untaken = 0 OR came_back IS NOT NULL AND state = 'delivered');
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
                             WHERE l.id IS NULL OR CASE WHEN jsonb_typeof(b.value) = 'number' THEN (b.value)::numeric < 1 OR (b.value)::numeric > l.quantity OR (b.value)::numeric % 1 <> 0 ELSE true END
                        ) OR (SELECT sum((b.value)::numeric) FROM jsonb_each(NEW.came_back) b) >= (SELECT sum(l.quantity) FROM public.order_lines l WHERE l.order_id = NEW.id) THEN
                            RAISE EXCEPTION 'These are not a part of the pieces' USING ERRCODE = 'PS009';
                        END IF;
                        NEW.ended_at := clock_timestamp();
                        RETURN NEW;
                    END IF;

                    IF NEW.state = 'sent' THEN
                        IF EXISTS (SELECT 1 FROM public.return_checks r WHERE r.order_id = OLD.id) THEN
                            RAISE EXCEPTION 'What came back was already looked at' USING ERRCODE = 'PS010';
                        END IF;
                        NEW.came_back := NULL;
                        NEW.untaken := 0;
                        NEW.total := OLD.total + OLD.untaken;
                        RETURN NEW;
                    END IF;
                    RAISE EXCEPTION 'What was taken in part is settled' USING ERRCODE = 'PS006';
                END $$;
            REVOKE ALL ON FUNCTION a_part_of_order() FROM PUBLIC;
            CREATE TRIGGER a_part BEFORE UPDATE ON orders FOR EACH ROW
                WHEN ((NEW.came_back, NEW.untaken) IS DISTINCT FROM (OLD.came_back, OLD.untaken) OR OLD.came_back IS NOT NULL AND NEW.state <> OLD.state)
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

            GRANT UPDATE (came_back, untaken) ON orders TO poshora_app;
        SQL);
    }

    public function down(): void
    {
        OlderVersion::refuseIfPart();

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
            ALTER TABLE orders DROP COLUMN came_back, DROP COLUMN untaken;
            ALTER TABLE orders ADD CONSTRAINT orders_money CHECK (subtotal >= 0 AND delivery BETWEEN 0 AND 1000000 AND discount >= 0 AND lowered >= 0
                AND discount + lowered <= subtotal AND total = subtotal - discount - lowered + delivery);
            ALTER TABLE orders ADD CONSTRAINT orders_asked CHECK (asked_advance >= 0 AND asked_advance <= total);
        SQL);
    }
};
