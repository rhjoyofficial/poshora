<?php

use App\Support\OlderVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['suppliers', 'purchases', 'purchase_lines', 'supplier_moves', 'cost_entries', 'order_costs'];

    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('phone', 14)->nullable();
            $table->string('note', 200)->nullable();
            // Kept by the lines in supplier_moves, never written by the website.
            $table->bigInteger('due')->default(0);
            $table->timestampsTz();
            $table->unique(['shop_id', 'id']);
        });

        Schema::create('purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            // One form, one purchase, however often it is sent.
            $table->uuid('once_key');
            // None: bought in the market and paid at once.
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->date('day');
            $table->bigInteger('goods');
            $table->bigInteger('transport')->default(0);
            $table->bigInteger('paid')->default(0);
            $table->string('how', 8)->nullable();
            $table->string('bill', 40)->nullable();
            $table->string('note', 200)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('by_name', 80)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('undone_at')->nullable();
            $table->string('undone_why', 200)->nullable();
            $table->string('undone_by', 80)->nullable();
            $table->foreign(['shop_id', 'supplier_id'])->references(['shop_id', 'id'])->on('suppliers')->restrictOnDelete();
            $table->unique(['shop_id', 'id']);
            $table->unique(['shop_id', 'once_key']);
            $table->index(['shop_id', 'day', 'id']);
            $table->index(['shop_id', 'supplier_id', 'id']);
        });

        Schema::create('purchase_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('purchase_id');
            $table->unsignedBigInteger('variant_id');
            $table->string('name', 120);
            $table->string('label', 90)->default('');
            $table->integer('quantity');
            // For all pieces of the line, so 7 for 1,000 taka is exact.
            $table->bigInteger('amount');
            // Its part of the transport.
            $table->bigInteger('share')->default(0);
            $table->foreign(['shop_id', 'purchase_id'])->references(['shop_id', 'id'])->on('purchases')->cascadeOnDelete();
            $table->foreign(['shop_id', 'variant_id'])->references(['shop_id', 'id'])->on('variants')->restrictOnDelete();
            $table->unique(['purchase_id', 'variant_id']);
            $table->index(['shop_id', 'variant_id']);
        });

        Schema::create('supplier_moves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('supplier_id');
            $table->uuid('once_key')->nullable();
            $table->string('kind', 10);
            // Over zero: the shop owes more. Under zero: it owes less.
            $table->bigInteger('amount');
            $table->unsignedBigInteger('purchase_id')->nullable();
            $table->date('day');
            $table->string('how', 8)->nullable();
            $table->string('note', 200)->nullable();
            $table->bigInteger('due_after')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('by_name', 80)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign(['shop_id', 'supplier_id'])->references(['shop_id', 'id'])->on('suppliers')->restrictOnDelete();
            $table->foreign(['shop_id', 'purchase_id'])->references(['shop_id', 'id'])->on('purchases')->restrictOnDelete();
            $table->unique(['shop_id', 'once_key']);
            $table->index(['supplier_id', 'id']);
            $table->index('purchase_id');
        });

        Schema::create('cost_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->uuid('once_key');
            $table->date('day');
            $table->string('kind', 8);
            $table->bigInteger('amount');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->string('note', 200)->nullable();
            // A counter line. The first one stays to be seen.
            $table->unsignedBigInteger('undoes')->nullable()->unique();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('by_name', 80)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['shop_id', 'id']);
            $table->foreign(['shop_id', 'product_id'])->references(['shop_id', 'id'])->on('products')->restrictOnDelete();
            $table->unique(['shop_id', 'once_key']);
            $table->index(['shop_id', 'day', 'id']);
        });
        Schema::table('cost_entries', fn (Blueprint $table) => $table->foreign(['shop_id', 'undoes'])->references(['shop_id', 'id'])->on('cost_entries')->restrictOnDelete());

        // What the courier really took for an order. The courier's own first word stands on the parcel.
        Schema::create('order_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->string('source', 8);
            $table->bigInteger('amount');
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('by_name', 80)->nullable();
            $table->timestampsTz();
            $table->foreign(['shop_id', 'order_id'])->references(['shop_id', 'id'])->on('orders')->cascadeOnDelete();
            $table->unique(['order_id', 'source']);
            $table->index('shop_id');
        });

        DB::unprepared(<<<'SQL'
            CREATE UNIQUE INDEX suppliers_name ON suppliers (shop_id, lower(name));
            CREATE INDEX orders_delivered ON orders (shop_id, delivered_at) WHERE delivered_at IS NOT NULL;
            CREATE INDEX moves_day ON stock_moves (shop_id, created_at) WHERE kind IN ('damaged','lost');
            CREATE INDEX orders_ended ON orders (shop_id, ended_at) WHERE state = 'returned';

            ALTER TABLE purchases ADD CONSTRAINT purchases_money CHECK (goods BETWEEN 0 AND 100000000000 AND transport BETWEEN 0 AND 100000000000 AND paid BETWEEN 0 AND goods + transport);
            ALTER TABLE purchases ADD CONSTRAINT purchases_market CHECK (supplier_id IS NOT NULL OR paid = goods + transport);
            ALTER TABLE purchases ADD CONSTRAINT purchases_how CHECK ((how IS NOT NULL) = (paid > 0) AND (how IS NULL OR how IN ('cash','bkash','nagad','rocket','bank')));
            ALTER TABLE purchases ADD CONSTRAINT purchases_undone CHECK ((undone_at IS NULL) = (undone_why IS NULL));
            ALTER TABLE purchase_lines ADD CONSTRAINT purchase_lines_size CHECK (quantity BETWEEN 1 AND 1000000 AND amount BETWEEN 0 AND 100000000000 AND share BETWEEN 0 AND 100000000000);
            ALTER TABLE supplier_moves ADD CONSTRAINT supplier_moves_kind CHECK (amount <> 0 AND CASE kind
                WHEN 'opening'   THEN purchase_id IS NULL
                WHEN 'corrected' THEN purchase_id IS NULL AND note IS NOT NULL
                WHEN 'purchase'  THEN amount > 0 AND purchase_id IS NOT NULL
                WHEN 'payment'   THEN amount < 0 AND how IS NOT NULL
                WHEN 'sent_back' THEN amount < 0 AND purchase_id IS NOT NULL
                WHEN 'undo'      THEN purchase_id IS NOT NULL
                ELSE false END);
            ALTER TABLE supplier_moves ADD CONSTRAINT supplier_moves_how CHECK (how IS NULL OR how IN ('cash','bkash','nagad','rocket','bank'));
            ALTER TABLE cost_entries ADD CONSTRAINT cost_entries_kind CHECK (kind IN ('ads','packing','staff','rent','other'));
            ALTER TABLE cost_entries ADD CONSTRAINT cost_entries_amount CHECK (CASE WHEN undoes IS NULL THEN amount BETWEEN 1 AND 100000000000 ELSE amount BETWEEN -100000000000 AND -1 END);
            ALTER TABLE cost_entries ADD CONSTRAINT cost_entries_product CHECK (product_id IS NULL OR kind = 'ads');
            ALTER TABLE order_costs ADD CONSTRAINT order_costs_source CHECK (source IN ('person','payout'));
            ALTER TABLE order_costs ADD CONSTRAINT order_costs_amount CHECK (amount BETWEEN 0 AND 100000000);

            CREATE OR REPLACE FUNCTION stamp_person() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    NEW.user_id := public.current_person();
                    NEW.created_at := clock_timestamp();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER stamp BEFORE INSERT ON purchases FOR EACH ROW EXECUTE FUNCTION stamp_person();
            CREATE TRIGGER stamp BEFORE INSERT ON order_costs FOR EACH ROW EXECUTE FUNCTION stamp_person();

            -- The head of a purchase and its lines tell the same story.
            CREATE OR REPLACE FUNCTION purchase_adds_up() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE head public.purchases; one bigint;
                BEGIN
                    one := CASE TG_TABLE_NAME WHEN 'purchases' THEN NEW.id ELSE (to_jsonb(NEW)->>'purchase_id')::bigint END;
                    SELECT * INTO head FROM public.purchases p WHERE p.id = one;
                    IF FOUND AND NOT EXISTS (SELECT 1 FROM public.purchase_lines l WHERE l.purchase_id = one
                        HAVING count(*) > 0 AND sum(l.amount) = head.goods AND sum(l.share) = head.transport) THEN
                        RAISE EXCEPTION 'The purchase does not add up' USING ERRCODE = 'PS009';
                    END IF;
                    RETURN NULL;
                END $$;
            CREATE CONSTRAINT TRIGGER adds_up AFTER INSERT ON purchases DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION purchase_adds_up();
            CREATE CONSTRAINT TRIGGER adds_up AFTER INSERT ON purchase_lines DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION purchase_adds_up();

            -- Undone once, and never again.
            CREATE OR REPLACE FUNCTION undo_once() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF OLD.undone_at IS NOT NULL OR NEW.undone_at IS NULL THEN
                        RAISE EXCEPTION 'A purchase is undone once' USING ERRCODE = 'PS006';
                    END IF;
                    NEW.undone_at := clock_timestamp();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER undo_once BEFORE UPDATE ON purchases FOR EACH ROW EXECUTE FUNCTION undo_once();

            -- A line and the due of the supplier are one step.
            CREATE OR REPLACE FUNCTION add_supplier_move() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    UPDATE public.suppliers s SET due = s.due + NEW.amount
                     WHERE s.id = NEW.supplier_id AND s.shop_id = NEW.shop_id AND s.shop_id = public.current_shop()
                    RETURNING s.due INTO NEW.due_after;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'No such supplier in this shop' USING ERRCODE = 'PS404';
                    END IF;
                    IF NEW.purchase_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM public.purchases p WHERE p.id = NEW.purchase_id AND p.supplier_id = NEW.supplier_id) THEN
                        RAISE EXCEPTION 'The purchase is of another supplier' USING ERRCODE = 'PS006';
                    END IF;
                    -- Taken under the lock on the supplier, so the lines stand in the order of the sums.
                    NEW.id := nextval('public.supplier_moves_id_seq');
                    NEW.user_id := public.current_person();
                    NEW.created_at := clock_timestamp();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER add BEFORE INSERT ON supplier_moves FOR EACH ROW EXECUTE FUNCTION add_supplier_move();

            -- A counter line is the first line turned round: same day, same kind, same money.
            CREATE OR REPLACE FUNCTION add_cost_entry() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF NEW.undoes IS NOT NULL AND NOT EXISTS (SELECT 1 FROM public.cost_entries c
                        WHERE c.id = NEW.undoes AND c.shop_id = NEW.shop_id AND c.undoes IS NULL AND c.day = NEW.day AND c.kind = NEW.kind
                          AND c.amount = -NEW.amount AND c.product_id IS NOT DISTINCT FROM NEW.product_id) THEN
                        RAISE EXCEPTION 'The counter line does not fit' USING ERRCODE = 'PS006';
                    END IF;
                    NEW.user_id := public.current_person();
                    NEW.created_at := clock_timestamp();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER add BEFORE INSERT ON cost_entries FOR EACH ROW EXECUTE FUNCTION add_cost_entry();

            -- A charge may be put right, but what stood there before is kept.
            CREATE OR REPLACE FUNCTION keep_old_charge() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF NEW.amount <> OLD.amount THEN
                        INSERT INTO public.audit_entries (shop_id, user_id, by_name, action, subject_type, subject_id, before, after, created_at)
                        VALUES (OLD.shop_id, public.current_person(), NEW.by_name, 'order_cost.changed', 'order', OLD.order_id,
                                jsonb_build_object('source', OLD.source, 'amount', OLD.amount, 'by', OLD.by_name), jsonb_build_object('source', NEW.source, 'amount', NEW.amount), clock_timestamp());
                    END IF;
                    RETURN NULL;
                END $$;
            CREATE TRIGGER keep_old AFTER UPDATE ON order_costs FOR EACH ROW EXECUTE FUNCTION keep_old_charge();

            REVOKE ALL ON FUNCTION stamp_person(), purchase_adds_up(), undo_once(), add_supplier_move(), add_cost_entry(), keep_old_charge() FROM PUBLIC;
        SQL);

        foreach (self::TABLES as $table) {
            DB::unprepared("
                ALTER TABLE $table ENABLE ROW LEVEL SECURITY;
                CREATE POLICY own_shop ON $table USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
                GRANT SELECT ON $table TO poshora_app;
                GRANT USAGE ON SEQUENCE {$table}_id_seq TO poshora_app;
            ");
        }

        DB::unprepared(<<<'SQL'
            GRANT INSERT (shop_id, name, phone, note, created_at, updated_at), UPDATE (name, phone, note, updated_at) ON suppliers TO poshora_app;
            GRANT INSERT ON purchases, purchase_lines, supplier_moves, cost_entries, order_costs TO poshora_app;
            GRANT UPDATE (undone_at, undone_why, undone_by) ON purchases TO poshora_app;
            GRANT UPDATE (amount, by_name, updated_at) ON order_costs TO poshora_app;
        SQL);
    }

    public function down(): void
    {
        OlderVersion::refuseIfProfit();

        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
        DB::unprepared(<<<'SQL'
            DROP FUNCTION stamp_person(), purchase_adds_up(), undo_once(), add_supplier_move(), add_cost_entry(), keep_old_charge();
            DROP INDEX orders_delivered, orders_ended, moves_day;
        SQL);
    }
};
