<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['order_payments', 'customer_notes'];

    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // Taka off that the seller gives by hand, apart from any coupon.
            $table->bigInteger('lowered')->default(0);
            $table->bigInteger('asked_advance')->default(0);
            // Kept by the payment lines, never written by the website.
            $table->bigInteger('paid')->default(0);
            // Goes up with every change, so an old page can be told apart.
            $table->integer('version')->default(1);
            foreach (['confirmed_at', 'sent_at', 'delivered_at', 'ended_at'] as $moment) {
                $table->timestampTz($moment)->nullable();
            }
        });

        Schema::table('shop_fronts', function (Blueprint $table) {
            $table->boolean('advance_on')->default(false);
            $table->smallInteger('advance_under')->default(60);
            $table->smallInteger('advance_after')->default(3);
            $table->string('bill_foot', 120)->nullable();
        });

        Schema::table('customers', fn (Blueprint $table) => $table->index(['shop_id', 'updated_at']));

        Schema::create('order_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            // Made with the form, so a double tap writes one line only.
            $table->uuid('once_key');
            // A wrong line is put right by a minus line.
            $table->bigInteger('amount');
            $table->string('how', 8);
            $table->string('reference', 60)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('by_name', 80)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign(['shop_id', 'order_id'])->references(['shop_id', 'id'])->on('orders')->cascadeOnDelete();
            $table->unique(['shop_id', 'once_key']);
            $table->index(['order_id', 'id']);
        });

        Schema::create('customer_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('customer_id');
            $table->string('text', 300);
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('by_name', 80)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign(['shop_id', 'customer_id'])->references(['shop_id', 'id'])->on('customers')->cascadeOnDelete();
            $table->index(['customer_id', 'id']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE orders DROP CONSTRAINT orders_state, DROP CONSTRAINT orders_source, DROP CONSTRAINT orders_money;
            ALTER TABLE orders ADD CONSTRAINT orders_state CHECK (state IN ('new','confirmed','packed','sent','delivered','returned','cancelled'));
            ALTER TABLE orders ADD CONSTRAINT orders_source CHECK (source IN ('shop','landing','hand','message'));
            ALTER TABLE orders ADD CONSTRAINT orders_money CHECK (
                subtotal >= 0 AND delivery BETWEEN 0 AND 1000000 AND discount >= 0 AND lowered >= 0
                AND discount + lowered <= subtotal AND total = subtotal - discount - lowered + delivery);
            ALTER TABLE orders ADD CONSTRAINT orders_paid CHECK (paid BETWEEN 0 AND total);
            -- Written any other way it would get past the rules about orders.
            ALTER TABLE stock_holds ADD CONSTRAINT holds_ref CHECK (ref_type = lower(ref_type));
            ALTER TABLE orders ADD CONSTRAINT orders_asked CHECK (asked_advance BETWEEN 0 AND total);
            ALTER TABLE shop_fronts ADD CONSTRAINT fronts_advance CHECK (advance_under BETWEEN 1 AND 100 AND advance_after BETWEEN 1 AND 50);
            ALTER TABLE order_payments ADD CONSTRAINT payments_amount CHECK (amount <> 0);
            ALTER TABLE order_payments ADD CONSTRAINT payments_how CHECK (how IN ('cash','bkash','nagad','rocket','bank'));

            -- Which step may follow which. The website has the same list; this one is the lock.
            CREATE OR REPLACE FUNCTION move_order() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF NEW.state <> OLD.state THEN
                        IF NOT (OLD.state, NEW.state) IN (
                            ('new','confirmed'), ('new','cancelled'),
                            ('confirmed','packed'), ('confirmed','cancelled'),
                            ('packed','confirmed'), ('packed','cancelled'), ('packed','sent'),
                            ('sent','delivered'), ('sent','returned'),
                            ('delivered','returned'), ('delivered','sent'), ('returned','sent'),
                            ('cancelled','new')) THEN
                            RAISE EXCEPTION 'An order cannot go from % to %', OLD.state, NEW.state USING ERRCODE = 'PS006';
                        END IF;
                        CASE NEW.state
                            WHEN 'confirmed' THEN NEW.confirmed_at := coalesce(OLD.confirmed_at, clock_timestamp());
                            WHEN 'sent' THEN
                                NEW.sent_at := coalesce(OLD.sent_at, clock_timestamp());
                                NEW.delivered_at := NULL;
                                NEW.ended_at := NULL;
                            WHEN 'delivered' THEN NEW.delivered_at := clock_timestamp();
                            WHEN 'returned', 'cancelled' THEN NEW.ended_at := clock_timestamp();
                            WHEN 'new' THEN
                                NEW.confirmed_at := NULL;
                                NEW.ended_at := NULL;
                            ELSE NULL;
                        END CASE;
                    END IF;

                    -- What was agreed with the buyer stands still once the parcel is made.
                    IF OLD.state NOT IN ('new','confirmed') AND
                       (NEW.name, NEW.phone, NEW.address, NEW.area, NEW.customer_id, NEW.subtotal, NEW.discount, NEW.lowered, NEW.delivery)
                       IS DISTINCT FROM
                       (OLD.name, OLD.phone, OLD.address, OLD.area, OLD.customer_id, OLD.subtotal, OLD.discount, OLD.lowered, OLD.delivery) THEN
                        RAISE EXCEPTION 'This order is closed for changes' USING ERRCODE = 'PS006';
                    END IF;

                    NEW.version := OLD.version + 1;
                    NEW.updated_at := clock_timestamp();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER move BEFORE UPDATE ON orders FOR EACH ROW EXECUTE FUNCTION move_order();

            -- An order starts at the start. Money and steps come afterwards, each with its own rule.
            CREATE OR REPLACE FUNCTION start_order() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF NEW.state <> 'new' OR NEW.paid <> 0 OR NEW.version <> 1
                       OR num_nonnulls(NEW.confirmed_at, NEW.sent_at, NEW.delivered_at, NEW.ended_at) > 0 THEN
                        RAISE EXCEPTION 'An order starts as new and unpaid' USING ERRCODE = 'PS006';
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER start BEFORE INSERT ON orders FOR EACH ROW EXECUTE FUNCTION start_order();

            CREATE OR REPLACE FUNCTION open_for_lines() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE now_in text;
                BEGIN
                    SELECT o.state INTO now_in FROM public.orders o
                     WHERE o.id = CASE TG_OP WHEN 'DELETE' THEN OLD.order_id ELSE NEW.order_id END;
                    -- No order: it is being removed as a whole, together with its lines.
                    IF now_in IS NOT NULL AND now_in NOT IN ('new','confirmed') THEN
                        RAISE EXCEPTION 'This order is closed for changes' USING ERRCODE = 'PS006';
                    END IF;
                    RETURN CASE TG_OP WHEN 'DELETE' THEN OLD ELSE NEW END;
                END $$;
            CREATE TRIGGER open_for_lines BEFORE INSERT OR UPDATE OR DELETE ON order_lines FOR EACH ROW EXECUTE FUNCTION open_for_lines();

            CREATE OR REPLACE FUNCTION order_adds_up() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE wanted bigint; found bigint; which bigint; gone jsonb := to_jsonb(OLD); here jsonb := to_jsonb(NEW);
                BEGIN
                    which := (coalesce(here, gone)->>CASE TG_TABLE_NAME WHEN 'orders' THEN 'id' ELSE 'order_id' END)::bigint;
                    SELECT o.subtotal INTO wanted FROM public.orders o WHERE o.id = which;
                    SELECT sum(l.price * l.quantity) INTO found FROM public.order_lines l WHERE l.order_id = which;
                    IF wanted IS NOT NULL AND wanted IS DISTINCT FROM found THEN
                        RAISE EXCEPTION 'The lines do not add up to the order' USING ERRCODE = 'PS005';
                    END IF;
                    RETURN NULL;
                END $$;
            DROP TRIGGER adds_up ON order_lines;
            CREATE CONSTRAINT TRIGGER adds_up AFTER INSERT OR UPDATE OR DELETE ON order_lines DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION order_adds_up();

            -- Looked at when the work is finished: what is kept on the shelf is what the open
            -- orders say, line by line, and what was sent has left the shelf.
            CREATE OR REPLACE FUNCTION order_fits_the_shelf() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE which bigint; now_in text; wanted text; whose bigint; here jsonb := coalesce(to_jsonb(NEW), to_jsonb(OLD));
                BEGIN
                    IF TG_TABLE_NAME = 'stock_holds' AND here->>'ref_type' <> 'order' THEN
                        RETURN NULL;
                    END IF;
                    which := (here->>CASE TG_TABLE_NAME WHEN 'orders' THEN 'id' WHEN 'order_lines' THEN 'order_id' ELSE 'ref_id' END)::bigint;
                    SELECT o.state, o.shop_id INTO now_in, whose FROM public.orders o WHERE o.id = which AND o.shop_id = (here->>'shop_id')::bigint;
                    IF now_in IS NULL THEN
                        IF TG_TABLE_NAME = 'stock_holds' AND here->>'state' = 'held' THEN
                            RAISE EXCEPTION 'There is no such order to keep goods for' USING ERRCODE = 'PS404';
                        END IF;
                        RETURN NULL;
                    END IF;
                    wanted := CASE WHEN now_in IN ('confirmed','packed') THEN 'held' WHEN now_in IN ('sent','delivered','returned') THEN 'used' END;
                    IF EXISTS (
                        SELECT 1 FROM (SELECT l.variant_id, l.quantity FROM public.order_lines l
                                        WHERE l.order_id = which AND wanted IS NOT NULL) line
                          FULL JOIN (SELECT h.variant_id, h.quantity, h.state FROM public.stock_holds h
                                      WHERE h.shop_id = whose AND h.ref_type = 'order' AND h.ref_id = which AND h.state IN ('held','used')) kept
                            USING (variant_id)
                         WHERE line.quantity IS DISTINCT FROM kept.quantity OR kept.state IS DISTINCT FROM wanted) THEN
                        RAISE EXCEPTION 'The kept pieces do not fit the order' USING ERRCODE = 'PS007';
                    END IF;
                    RETURN NULL;
                END $$;
            CREATE CONSTRAINT TRIGGER fits_shelf AFTER UPDATE ON orders DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW WHEN (OLD.state IS DISTINCT FROM NEW.state) EXECUTE FUNCTION order_fits_the_shelf();
            CREATE CONSTRAINT TRIGGER fits_shelf AFTER INSERT OR UPDATE OR DELETE ON order_lines DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION order_fits_the_shelf();
            CREATE CONSTRAINT TRIGGER fits_order AFTER INSERT OR UPDATE ON stock_holds DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION order_fits_the_shelf();

            -- A payment line and the sum on the order are one step.
            CREATE OR REPLACE FUNCTION add_payment() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    UPDATE public.orders o SET paid = o.paid + NEW.amount
                     WHERE o.id = NEW.order_id AND o.shop_id = NEW.shop_id AND o.shop_id = public.current_shop();
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'No such order in this shop' USING ERRCODE = 'PS404';
                    END IF;
                    -- Money is taken only while the parcel is here. It can be given back at any time.
                    IF NEW.amount > 0 AND NOT EXISTS (SELECT 1 FROM public.orders o WHERE o.id = NEW.order_id AND o.state IN ('new','confirmed','packed')) THEN
                        RAISE EXCEPTION 'This order takes no more money' USING ERRCODE = 'PS006';
                    END IF;
                    NEW.user_id := public.current_person();
                    NEW.created_at := clock_timestamp();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER add BEFORE INSERT ON order_payments FOR EACH ROW EXECUTE FUNCTION add_payment();
            CREATE TRIGGER stamp BEFORE INSERT ON customer_notes FOR EACH ROW EXECUTE FUNCTION stamp_order_event();

            REVOKE ALL ON FUNCTION start_order(), move_order(), open_for_lines(), order_fits_the_shelf(), add_payment() FROM PUBLIC;
        SQL);

        foreach (self::TABLES as $table) {
            DB::unprepared("
                ALTER TABLE $table ENABLE ROW LEVEL SECURITY;
                CREATE POLICY own_shop ON $table USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            ");
        }

        DB::unprepared(<<<'SQL'
            GRANT SELECT, INSERT ON order_payments, customer_notes TO poshora_app;
            GRANT UPDATE (customer_id, name, phone, address, area, note, subtotal, discount, lowered, delivery, total, asked_advance, state, updated_at) ON orders TO poshora_app;
            GRANT UPDATE (quantity), DELETE ON order_lines TO poshora_app;
            GRANT USAGE ON SEQUENCE order_payments_id_seq, customer_notes_id_seq TO poshora_app;
        SQL);
    }

    public function down(): void
    {
        if (DB::table('orders')->where('state', '<>', 'new')->orWhereIn('source', ['hand', 'message'])->orWhere('lowered', '>', 0)->orWhere('paid', '>', 0)->orWhere('asked_advance', '>', 0)->exists()
            || DB::table('shop_fronts')->where('advance_on', true)->orWhere('advance_under', '<>', 60)->orWhere('advance_after', '<>', 3)->orWhereNotNull('bill_foot')->exists()
            || DB::table('order_payments')->exists() || DB::table('customer_notes')->exists()) {
            throw new RuntimeException('There are orders, payments, notes or settings that the older version cannot keep.');
        }

        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
        DB::unprepared(<<<'SQL'
            REVOKE UPDATE (customer_id, name, phone, address, area, note, subtotal, discount, lowered, delivery, total, asked_advance, state, updated_at) ON orders FROM poshora_app;
            REVOKE UPDATE (quantity), DELETE ON order_lines FROM poshora_app;
            ALTER TABLE stock_holds DROP CONSTRAINT holds_ref;
            DROP TRIGGER start ON orders;
            DROP TRIGGER move ON orders;
            DROP TRIGGER fits_shelf ON orders;
            DROP TRIGGER fits_shelf ON order_lines;
            DROP TRIGGER open_for_lines ON order_lines;
            DROP TRIGGER fits_order ON stock_holds;
            DROP FUNCTION start_order(), move_order(), open_for_lines(), order_fits_the_shelf(), add_payment();
            ALTER TABLE orders DROP CONSTRAINT orders_state, DROP CONSTRAINT orders_source, DROP CONSTRAINT orders_money;
        SQL);
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn([
            'lowered', 'asked_advance', 'paid', 'version', 'confirmed_at', 'sent_at', 'delivered_at', 'ended_at',
        ]));
        Schema::table('customers', fn (Blueprint $table) => $table->dropIndex(['shop_id', 'updated_at']));
        Schema::table('shop_fronts', fn (Blueprint $table) => $table->dropColumn(['advance_on', 'advance_under', 'advance_after', 'bill_foot']));
        DB::unprepared(<<<'SQL'
            ALTER TABLE orders ADD CONSTRAINT orders_state CHECK (state IN ('new'));
            ALTER TABLE orders ADD CONSTRAINT orders_source CHECK (source IN ('shop','landing'));
            ALTER TABLE orders ADD CONSTRAINT orders_money CHECK (
                subtotal >= 0 AND delivery >= 0 AND discount >= 0 AND discount <= subtotal
                AND total = subtotal - discount + delivery);
        SQL);
    }
};
