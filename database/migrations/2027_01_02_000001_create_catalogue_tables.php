<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['categories', 'products', 'variants', 'product_photos', 'stock_levels', 'stock_moves', 'stock_holds'];

    public function up(): void
    {
        // Every table repeats shop_id, and every link between them carries it too.
        // A foreign key does not look at row rules, so a link by id alone could
        // point into another shop.
        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->smallInteger('position')->default(0);
            $table->timestampsTz();
            $table->unique(['shop_id', 'id']);
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('category_id')->nullable();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->string('status', 8)->default('draft');
            $table->string('option1_name', 30)->nullable();
            $table->string('option2_name', 30)->nullable();
            // Goes up with every save, so a page opened before it can be told.
            $table->integer('version')->default(1);
            $table->timestampsTz();
            $table->unique(['shop_id', 'id']);
            $table->index(['shop_id', 'status', 'id']);
        });

        Schema::create('variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->string('option1', 40)->default('');
            $table->string('option2', 40)->default('');
            $table->string('sku', 40)->nullable();
            // Whole poisha, never a floating number.
            $table->bigInteger('price');
            $table->bigInteger('offer_price')->nullable();
            $table->integer('low_at')->nullable();
            $table->boolean('sell_without_stock')->default(false);
            // Old orders keep pointing here, so a variant is retired, not deleted.
            $table->boolean('active')->default(true);
            $table->smallInteger('position')->default(0);
            $table->timestampsTz();
            $table->foreign(['shop_id', 'product_id'])->references(['shop_id', 'id'])->on('products')->cascadeOnDelete();
            $table->unique(['shop_id', 'id']);
        });

        Schema::create('product_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->string('path', 120);
            $table->smallInteger('width');
            $table->smallInteger('height');
            $table->smallInteger('position')->default(0);
            $table->timestampsTz();
            $table->foreign(['shop_id', 'product_id'])->references(['shop_id', 'id'])->on('products')->cascadeOnDelete();
            $table->index(['shop_id', 'product_id', 'position']);
        });

        Schema::create('stock_levels', function (Blueprint $table) {
            $table->unsignedBigInteger('variant_id')->primary();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->integer('on_hand')->default(0);
            $table->integer('held')->default(0);
            // The average of one piece, in poisha with four places after the point.
            $table->decimal('unit_cost', 16, 4)->nullable();
            // False until somebody has given a real number.
            $table->boolean('counted')->default(false);
            $table->foreign(['shop_id', 'variant_id'])->references(['shop_id', 'id'])->on('variants')->cascadeOnDelete();
            $table->index('shop_id');
        });

        Schema::create('stock_moves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('variant_id');
            $table->string('kind', 10);
            $table->integer('change');
            $table->bigInteger('unit_cost')->nullable();
            // What the person saw in the book while counting.
            $table->integer('seen')->nullable();
            $table->integer('left_after')->nullable();
            $table->string('note', 160)->nullable();
            $table->string('ref_type', 20)->nullable();
            $table->unsignedBigInteger('ref_id')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('by_name', 80)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign(['shop_id', 'variant_id'])->references(['shop_id', 'id'])->on('variants')->cascadeOnDelete();
            $table->index(['shop_id', 'variant_id', 'id']);
            $table->index(['shop_id', 'created_at']);
        });

        Schema::create('stock_holds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('variant_id');
            $table->integer('quantity');
            $table->string('ref_type', 20);
            $table->unsignedBigInteger('ref_id');
            $table->string('state', 8)->default('held');
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('ended_at')->nullable();
            $table->foreign(['shop_id', 'variant_id'])->references(['shop_id', 'id'])->on('variants')->cascadeOnDelete();
            $table->index(['shop_id', 'ref_type', 'ref_id']);
            $table->index(['shop_id', 'variant_id']);
        });

        DB::unprepared(<<<'SQL'
            CREATE UNIQUE INDEX categories_one_name ON categories (shop_id, lower(name));
            -- Only the link is cleared when a category goes, never the shop.
            ALTER TABLE products ADD CONSTRAINT products_category_fk FOREIGN KEY (shop_id, category_id)
                REFERENCES categories (shop_id, id) ON DELETE SET NULL (category_id);
            CREATE INDEX moves_ref ON stock_moves (shop_id, ref_type, ref_id) WHERE ref_type IS NOT NULL;
            CREATE UNIQUE INDEX holds_once ON stock_holds (ref_type, ref_id, variant_id) WHERE state = 'held';

            -- Only among those in use: a retired size does not block its name. Checked
            -- at the end of the work, so two sizes can swap their names.
            ALTER TABLE variants ADD CONSTRAINT variants_once EXCLUDE USING btree
                (shop_id WITH =, product_id WITH =, option1 WITH =, option2 WITH =) WHERE (active) DEFERRABLE INITIALLY DEFERRED;
            ALTER TABLE variants ADD CONSTRAINT variants_code_once EXCLUDE USING btree
                (shop_id WITH =, lower(sku) WITH =) WHERE (active AND sku IS NOT NULL) DEFERRABLE INITIALLY DEFERRED;

            ALTER TABLE products ADD CONSTRAINT products_status_known CHECK (status IN ('draft','live'));
            ALTER TABLE products ADD CONSTRAINT products_first_option_first CHECK (option2_name IS NULL OR option1_name IS NOT NULL);
            ALTER TABLE variants ADD CONSTRAINT variants_price CHECK (price >= 0 AND price <= 100000000000);
            ALTER TABLE variants ADD CONSTRAINT variants_offer CHECK (offer_price >= 0 AND offer_price < price);
            ALTER TABLE variants ADD CONSTRAINT variants_low CHECK (low_at BETWEEN 1 AND 1000000);
            ALTER TABLE stock_levels ADD CONSTRAINT levels_held CHECK (held >= 0);
            ALTER TABLE stock_holds ADD CONSTRAINT holds_quantity CHECK (quantity BETWEEN 1 AND 1000000);
            ALTER TABLE stock_holds ADD CONSTRAINT holds_state CHECK (state IN ('held','released','used'));
            ALTER TABLE stock_moves ADD CONSTRAINT moves_size CHECK (change BETWEEN -1000000 AND 1000000);
            ALTER TABLE stock_moves ADD CONSTRAINT moves_cost CHECK (unit_cost BETWEEN 0 AND 100000000000);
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

            -- The functions below run as the table owner. The website may add a
            -- move or a hold, and only these functions change the level.

            CREATE OR REPLACE FUNCTION open_stock_level() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    INSERT INTO public.stock_levels (variant_id, shop_id) VALUES (NEW.id, NEW.shop_id);
                    RETURN NULL;
                END $$;
            CREATE TRIGGER open_level AFTER INSERT ON variants FOR EACH ROW EXECUTE FUNCTION open_stock_level();

            CREATE OR REPLACE FUNCTION retire_variant() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE level public.stock_levels;
                BEGIN
                    SELECT * INTO level FROM public.stock_levels l WHERE l.variant_id = NEW.id FOR UPDATE;
                    IF level.on_hand <> 0 OR level.held <> 0 THEN
                        RAISE EXCEPTION 'There is still stock' USING ERRCODE = 'PS004';
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER retire BEFORE UPDATE OF active ON variants FOR EACH ROW
                WHEN (OLD.active AND NOT NEW.active) EXECUTE FUNCTION retire_variant();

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
            CREATE TRIGGER apply BEFORE INSERT ON stock_moves FOR EACH ROW EXECUTE FUNCTION apply_stock_move();

            CREATE OR REPLACE FUNCTION apply_stock_hold() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$
                DECLARE level public.stock_levels;
                BEGIN
                    IF TG_OP = 'UPDATE' AND (OLD.state <> 'held' OR NEW.state = 'held') THEN
                        RAISE EXCEPTION 'A hold ends once' USING ERRCODE = 'PS003';
                    END IF;
                    IF TG_OP = 'INSERT' AND NEW.state <> 'held' THEN
                        RAISE EXCEPTION 'A hold starts as held' USING ERRCODE = 'PS003';
                    END IF;

                    SELECT * INTO level FROM public.stock_levels l
                     WHERE l.variant_id = NEW.variant_id AND l.shop_id = public.current_shop() AND l.shop_id = NEW.shop_id
                       FOR UPDATE;
                    IF NOT FOUND THEN
                        RAISE EXCEPTION 'No such variant in this shop' USING ERRCODE = 'PS404';
                    END IF;

                    IF TG_OP = 'UPDATE' THEN
                        UPDATE public.stock_levels l SET held = l.held - OLD.quantity WHERE l.variant_id = NEW.variant_id;
                        NEW.ended_at := clock_timestamp();
                        RETURN NEW;
                    END IF;

                    IF NOT (SELECT v.active AND (v.sell_without_stock OR level.on_hand - level.held >= NEW.quantity)
                              FROM public.variants v WHERE v.id = NEW.variant_id) THEN
                        RAISE EXCEPTION 'Not enough stock' USING ERRCODE = 'PS001';
                    END IF;
                    UPDATE public.stock_levels l SET held = l.held + NEW.quantity WHERE l.variant_id = NEW.variant_id;
                    NEW.created_at := clock_timestamp();
                    NEW.ended_at := NULL;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER apply BEFORE INSERT OR UPDATE ON stock_holds FOR EACH ROW EXECUTE FUNCTION apply_stock_hold();

            REVOKE ALL ON FUNCTION open_stock_level(), retire_variant(), apply_stock_move(), apply_stock_hold() FROM PUBLIC;
        SQL);

        foreach (self::TABLES as $table) {
            DB::unprepared("
                ALTER TABLE $table ENABLE ROW LEVEL SECURITY;
                CREATE POLICY own_shop ON $table USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            ");
        }

        DB::unprepared(<<<'SQL'
            GRANT SELECT, INSERT, UPDATE, DELETE ON categories, product_photos TO poshora_app;
            GRANT SELECT, INSERT, UPDATE ON products TO poshora_app;
            GRANT SELECT, INSERT ON variants TO poshora_app;
            GRANT UPDATE (option1, option2, sku, price, offer_price, low_at, sell_without_stock, active, position, updated_at) ON variants TO poshora_app;
            GRANT SELECT ON stock_levels TO poshora_app;
            GRANT SELECT, INSERT ON stock_moves, stock_holds TO poshora_app;
            GRANT UPDATE (state) ON stock_holds TO poshora_app;
            GRANT USAGE ON SEQUENCE categories_id_seq, products_id_seq, variants_id_seq, product_photos_id_seq,
                stock_moves_id_seq, stock_holds_id_seq TO poshora_app;
        SQL);
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
        DB::statement('DROP FUNCTION IF EXISTS open_stock_level(), retire_variant(), apply_stock_move(), apply_stock_hold()');
    }
};
