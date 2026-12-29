<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = [
        'shop_fronts', 'coupons', 'landing_pages', 'customers', 'order_counters',
        'orders', 'order_lines', 'order_events', 'unfinished_orders',
    ];

    public function up(): void
    {
        Schema::create('shop_fronts', function (Blueprint $table) {
            $table->unsignedBigInteger('shop_id')->primary();
            $table->foreign('shop_id')->references('id')->on('shops')->cascadeOnDelete();
            $table->string('look', 10)->default('loom');
            $table->string('headline', 80)->nullable();
            $table->string('intro', 200)->nullable();
            $table->string('picture', 120)->nullable();
            $table->smallInteger('picture_width')->nullable();
            $table->smallInteger('picture_height')->nullable();
            // Every contact has its own switch, and all of them start switched off.
            foreach (['phone' => 14, 'email' => 160, 'address' => 160, 'hours' => 60, 'licence' => 60] as $name => $length) {
                $table->string($name, $length)->nullable();
                $table->boolean("show_$name")->default(false);
            }
            $table->bigInteger('delivery_dhaka')->nullable();
            $table->bigInteger('delivery_outside')->nullable();
            $table->bigInteger('free_from')->nullable();
            $table->boolean('keep_unfinished')->default(true);
            $table->timestampsTz();
        });

        Schema::create('coupons', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('code', 20);
            $table->string('kind', 8);
            // Poisha for "taka", whole percent for "percent".
            $table->bigInteger('value');
            $table->bigInteger('least_total')->default(0);
            $table->integer('use_limit')->nullable();
            $table->integer('used')->default(0);
            $table->timestampTz('starts_at')->nullable();
            $table->timestampTz('ends_at')->nullable();
            $table->boolean('active')->default(true);
            $table->timestampsTz();
            $table->unique(['shop_id', 'id']);
            $table->unique(['shop_id', 'code']);
        });

        Schema::create('landing_pages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->string('slug', 60);
            $table->string('headline', 80);
            $table->text('body')->nullable();
            $table->boolean('live')->default(false);
            $table->timestampsTz();
            $table->foreign(['shop_id', 'product_id'])->references(['shop_id', 'id'])->on('products')->cascadeOnDelete();
            $table->unique(['shop_id', 'id']);
            $table->unique(['shop_id', 'slug']);
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('phone', 14);
            $table->string('name', 80);
            $table->timestampsTz();
            $table->unique(['shop_id', 'id']);
            $table->unique(['shop_id', 'phone']);
        });

        Schema::create('order_counters', function (Blueprint $table) {
            $table->unsignedBigInteger('shop_id')->primary();
            $table->foreign('shop_id')->references('id')->on('shops')->cascadeOnDelete();
            $table->integer('last')->default(1000);
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->integer('number');
            // 128 random bits. Whoever has it sees the order, so it is never listed.
            $table->char('token', 32)->unique();
            // Made with the checkout page, so one page can become one order only.
            $table->uuid('once_key');
            $table->unsignedBigInteger('customer_id');
            $table->string('name', 80);
            $table->string('phone', 14);
            $table->string('address', 300);
            $table->string('area', 8);
            $table->string('note', 300)->nullable();
            $table->bigInteger('subtotal');
            $table->bigInteger('discount')->default(0);
            $table->bigInteger('delivery');
            $table->bigInteger('total');
            $table->unsignedBigInteger('coupon_id')->nullable();
            $table->string('coupon_code', 20)->nullable();
            $table->string('pay_by', 10)->default('cod');
            $table->string('state', 12)->default('new');
            $table->string('source', 10)->default('shop');
            $table->unsignedBigInteger('landing_page_id')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign(['shop_id', 'customer_id'])->references(['shop_id', 'id'])->on('customers')->restrictOnDelete();
            $table->foreign(['shop_id', 'coupon_id'])->references(['shop_id', 'id'])->on('coupons')->restrictOnDelete();
            $table->unique(['shop_id', 'id']);
            $table->unique(['shop_id', 'number']);
            $table->unique(['shop_id', 'once_key']);
            $table->index(['shop_id', 'state', 'id']);
            $table->index(['shop_id', 'phone', 'id']);
        });

        Schema::create('order_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('variant_id');
            // Copied, so an old order reads the same after the product changes.
            $table->string('name', 120);
            $table->string('label', 90)->default('');
            $table->string('photo', 120)->nullable();
            $table->bigInteger('price');
            $table->integer('quantity');
            $table->foreign(['shop_id', 'order_id'])->references(['shop_id', 'id'])->on('orders')->cascadeOnDelete();
            $table->foreign(['shop_id', 'variant_id'])->references(['shop_id', 'id'])->on('variants')->restrictOnDelete();
            $table->unique(['order_id', 'variant_id']);
            $table->index(['shop_id', 'variant_id']);
        });

        Schema::create('order_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->string('kind', 20);
            $table->string('note', 300)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('by_name', 80)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign(['shop_id', 'order_id'])->references(['shop_id', 'id'])->on('orders')->cascadeOnDelete();
            $table->index(['order_id', 'id']);
        });

        Schema::create('unfinished_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->uuid('once_key');
            $table->string('phone', 14);
            $table->string('name', 80)->nullable();
            $table->string('address', 300)->nullable();
            $table->jsonb('basket');
            $table->timestampsTz();
            $table->unique(['shop_id', 'once_key']);
            $table->index(['shop_id', 'updated_at']);
            $table->index('updated_at');
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE shop_fronts ADD CONSTRAINT fronts_look CHECK (look IN ('loom','orchard','reading'));
            ALTER TABLE shop_fronts ADD CONSTRAINT fronts_money CHECK (
                delivery_dhaka BETWEEN 0 AND 1000000 AND delivery_outside BETWEEN 0 AND 1000000
                AND free_from BETWEEN 1 AND 100000000000);
            ALTER TABLE coupons ADD CONSTRAINT coupons_code CHECK (code ~ '^[A-Z0-9]{3,20}$');
            ALTER TABLE coupons ADD CONSTRAINT coupons_value CHECK (CASE kind
                WHEN 'taka' THEN value BETWEEN 1 AND 100000000000
                WHEN 'percent' THEN value BETWEEN 1 AND 100
                ELSE false END);
            ALTER TABLE coupons ADD CONSTRAINT coupons_least CHECK (least_total BETWEEN 0 AND 100000000000);
            ALTER TABLE coupons ADD CONSTRAINT coupons_used CHECK (used >= 0 AND (use_limit IS NULL OR (use_limit >= 1 AND used <= use_limit)));
            ALTER TABLE coupons ADD CONSTRAINT coupons_days CHECK (starts_at IS NULL OR ends_at IS NULL OR starts_at < ends_at);
            ALTER TABLE landing_pages ADD CONSTRAINT landing_slug CHECK (slug ~ '^[a-z0-9]+(-[a-z0-9]+)*$');

            -- Only the link is cleared when a landing page goes, never the shop.
            ALTER TABLE orders ADD CONSTRAINT orders_landing_fk FOREIGN KEY (shop_id, landing_page_id)
                REFERENCES landing_pages (shop_id, id) ON DELETE SET NULL (landing_page_id);
            CREATE INDEX orders_landing ON orders (landing_page_id) WHERE landing_page_id IS NOT NULL;
            ALTER TABLE orders ADD CONSTRAINT orders_money CHECK (
                subtotal >= 0 AND delivery >= 0 AND discount >= 0 AND discount <= subtotal
                AND total = subtotal - discount + delivery);
            ALTER TABLE orders ADD CONSTRAINT orders_area CHECK (area IN ('dhaka','outside'));
            ALTER TABLE orders ADD CONSTRAINT orders_token CHECK (token ~ '^[0-9a-f]{32}$');
            ALTER TABLE orders ADD CONSTRAINT orders_state CHECK (state IN ('new'));
            ALTER TABLE orders ADD CONSTRAINT orders_pay CHECK (pay_by IN ('cod'));
            ALTER TABLE orders ADD CONSTRAINT orders_source CHECK (source IN ('shop','landing'));
            ALTER TABLE orders ADD CONSTRAINT orders_coupon CHECK ((coupon_id IS NULL) = (coupon_code IS NULL) AND (coupon_id IS NOT NULL OR discount = 0));
            ALTER TABLE order_lines ADD CONSTRAINT lines_size CHECK (quantity BETWEEN 1 AND 1000 AND price BETWEEN 0 AND 100000000000);

            -- Every shop has its page settings and its order counter from the first moment.
            CREATE OR REPLACE FUNCTION open_shop_rows() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    INSERT INTO public.shop_fronts (shop_id, created_at, updated_at) VALUES (NEW.id, now(), now());
                    INSERT INTO public.order_counters (shop_id) VALUES (NEW.id);
                    RETURN NULL;
                END $$;
            CREATE TRIGGER open_rows AFTER INSERT ON shops FOR EACH ROW EXECUTE FUNCTION open_shop_rows();
            INSERT INTO shop_fronts (shop_id, created_at, updated_at) SELECT id, now(), now() FROM shops;
            INSERT INTO order_counters (shop_id) SELECT id FROM shops;

            -- The number is given in the same step as the order, so there is never a
            -- gap that looks like a lost order.
            CREATE OR REPLACE FUNCTION number_order() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    UPDATE public.order_counters c SET last = c.last + 1
                     WHERE c.shop_id = public.current_shop() AND c.shop_id = NEW.shop_id
                    RETURNING c.last INTO NEW.number;
                    IF NEW.number IS NULL THEN
                        RAISE EXCEPTION 'No such shop' USING ERRCODE = 'PS404';
                    END IF;
                    NEW.created_at := clock_timestamp();
                    NEW.updated_at := NEW.created_at;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER number BEFORE INSERT ON orders FOR EACH ROW EXECUTE FUNCTION number_order();

            -- Looked at when the work is finished: the lines must add up to the order.
            CREATE OR REPLACE FUNCTION order_adds_up() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE wanted bigint; found bigint; which bigint;
                BEGIN
                    which := CASE TG_TABLE_NAME WHEN 'orders' THEN (to_jsonb(NEW)->>'id')::bigint ELSE (to_jsonb(NEW)->>'order_id')::bigint END;
                    SELECT o.subtotal INTO wanted FROM public.orders o WHERE o.id = which;
                    SELECT sum(l.price * l.quantity) INTO found FROM public.order_lines l WHERE l.order_id = which;
                    IF wanted IS NOT NULL AND wanted IS DISTINCT FROM found THEN
                        RAISE EXCEPTION 'The lines do not add up to the order' USING ERRCODE = 'PS005';
                    END IF;
                    RETURN NULL;
                END $$;
            CREATE CONSTRAINT TRIGGER adds_up AFTER INSERT OR UPDATE ON orders DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION order_adds_up();
            CREATE CONSTRAINT TRIGGER adds_up AFTER INSERT OR UPDATE ON order_lines DEFERRABLE INITIALLY DEFERRED
                FOR EACH ROW EXECUTE FUNCTION order_adds_up();

            CREATE OR REPLACE FUNCTION stamp_order_event() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    NEW.user_id := public.current_person();
                    NEW.created_at := clock_timestamp();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER stamp BEFORE INSERT ON order_events FOR EACH ROW EXECUTE FUNCTION stamp_order_event();

            -- The clock runs without a shop, so it may only do this one thing.
            CREATE OR REPLACE FUNCTION forget_unfinished_orders() RETURNS integer
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE gone integer;
                BEGIN
                    DELETE FROM public.unfinished_orders WHERE updated_at < now() - interval '14 days';
                    GET DIAGNOSTICS gone = ROW_COUNT;
                    RETURN gone;
                END $$;

            REVOKE ALL ON FUNCTION open_shop_rows(), number_order(), order_adds_up(), stamp_order_event(), forget_unfinished_orders() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION forget_unfinished_orders() TO poshora_app;
        SQL);

        foreach (self::TABLES as $table) {
            DB::unprepared("
                ALTER TABLE $table ENABLE ROW LEVEL SECURITY;
                CREATE POLICY own_shop ON $table USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            ");
        }

        DB::unprepared(<<<'SQL'
            GRANT SELECT, UPDATE ON shop_fronts TO poshora_app;
            GRANT SELECT ON order_counters TO poshora_app;
            GRANT SELECT, INSERT, UPDATE ON coupons, customers TO poshora_app;
            GRANT SELECT, INSERT, UPDATE, DELETE ON landing_pages, unfinished_orders TO poshora_app;
            GRANT SELECT, INSERT ON orders, order_lines, order_events TO poshora_app;
            GRANT USAGE ON SEQUENCE coupons_id_seq, landing_pages_id_seq, customers_id_seq, orders_id_seq,
                order_lines_id_seq, order_events_id_seq, unfinished_orders_id_seq TO poshora_app;
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS open_rows ON shops');
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::dropIfExists($table);
        }
        DB::statement('DROP FUNCTION IF EXISTS open_shop_rows(), number_order(), order_adds_up(), stamp_order_event(), forget_unfinished_orders()');
    }
};
