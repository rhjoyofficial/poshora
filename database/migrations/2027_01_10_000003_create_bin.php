<?php

use App\Support\OlderVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Products, landing pages and orders can lie in a bin for thirty days before they are gone. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['products', 'landing_pages', 'orders'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->timestampTz('binned_at')->nullable();
            });
        }

        DB::unprepared(<<<'SQL'
            -- Nothing in the bin is at work. Every older rule for a hidden product, a page that is off and a cancelled order holds for it.
            ALTER TABLE products ADD CONSTRAINT products_bin CHECK (binned_at IS NULL OR status = 'draft');
            ALTER TABLE landing_pages ADD CONSTRAINT landing_bin CHECK (binned_at IS NULL OR NOT live);
            ALTER TABLE orders ADD CONSTRAINT orders_bin CHECK (binned_at IS NULL OR state = 'cancelled');

            CREATE INDEX products_binned ON products (shop_id, binned_at) WHERE binned_at IS NOT NULL;
            CREATE INDEX landing_pages_binned ON landing_pages (shop_id, binned_at) WHERE binned_at IS NOT NULL;
            CREATE INDEX orders_binned ON orders (shop_id, binned_at) WHERE binned_at IS NOT NULL;

            -- The counts over the list of orders are read from this index alone.
            DROP INDEX orders_shop_id_state_id_index;
            CREATE INDEX orders_shop_id_state_id_index ON orders (shop_id, state, id) INCLUDE (binned_at);

            -- The address of a page in the bin is free for a new one.
            ALTER TABLE landing_pages DROP CONSTRAINT landing_pages_shop_id_slug_unique;
            CREATE UNIQUE INDEX landing_pages_slug_once ON landing_pages (shop_id, slug) WHERE binned_at IS NULL;

            CREATE OR REPLACE FUNCTION product_to_bin() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE level record;
                BEGIN
                    FOR level IN SELECT l.on_hand, l.held FROM public.stock_levels l
                                   JOIN public.variants v ON v.id = l.variant_id
                                  WHERE v.product_id = NEW.id ORDER BY l.variant_id FOR UPDATE OF l LOOP
                        IF level.on_hand <> 0 OR level.held <> 0 THEN
                            RAISE EXCEPTION 'There is still stock' USING ERRCODE = 'PS004';
                        END IF;
                    END LOOP;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER to_bin BEFORE UPDATE ON products FOR EACH ROW
                WHEN (OLD.binned_at IS NULL AND NEW.binned_at IS NOT NULL) EXECUTE FUNCTION product_to_bin();

            -- A parcel can come back long after. Pieces that are there again must not lie where nobody sees them.
            CREATE OR REPLACE FUNCTION product_out_of_bin() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    UPDATE public.products p SET binned_at = NULL
                     WHERE p.id = (SELECT v.product_id FROM public.variants v WHERE v.id = NEW.variant_id) AND p.binned_at IS NOT NULL;
                    RETURN NULL;
                END $$;
            CREATE TRIGGER out_of_bin AFTER UPDATE ON stock_levels FOR EACH ROW
                WHEN ((NEW.on_hand <> 0 OR NEW.held <> 0) AND (NEW.on_hand, NEW.held) IS DISTINCT FROM (OLD.on_hand, OLD.held))
                EXECUTE FUNCTION product_out_of_bin();

            CREATE OR REPLACE FUNCTION order_to_bin() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF EXISTS (SELECT 1 FROM public.order_payments p WHERE p.order_id = NEW.id)
                       OR EXISTS (SELECT 1 FROM public.parcels p WHERE p.order_id = NEW.id) THEN
                        RAISE EXCEPTION 'An order with money or a parcel stays' USING ERRCODE = 'PS011';
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER to_bin BEFORE UPDATE ON orders FOR EACH ROW
                WHEN (OLD.binned_at IS NULL AND NEW.binned_at IS NOT NULL) EXECUTE FUNCTION order_to_bin();

            -- Whether no book needs this product. One that ever had pieces, was ordered or bought or had a cost stays, hidden.
            CREATE OR REPLACE FUNCTION in_no_book(which bigint) RETURNS boolean
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT NOT EXISTS (SELECT 1 FROM public.cost_entries c WHERE c.product_id = which)
                         AND NOT EXISTS (
                             SELECT 1 FROM public.variants v WHERE v.product_id = which AND (
                                 EXISTS (SELECT 1 FROM public.stock_moves m WHERE m.shop_id = v.shop_id AND m.variant_id = v.id AND m.change <> 0)
                                 OR EXISTS (SELECT 1 FROM public.order_lines l WHERE l.variant_id = v.id)
                                 OR EXISTS (SELECT 1 FROM public.purchase_lines l WHERE l.variant_id = v.id)
                                 OR EXISTS (SELECT 1 FROM public.return_checks r WHERE r.variant_id = v.id))) $$;

            -- The only place where an order, a product or its photos leave for good. Gives the photos back that nobody needs any more,
            -- and NULL if it has to stay.
            CREATE OR REPLACE FUNCTION drop_binned(what text, which bigint) RETURNS text[]
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE paths text[] := '{}'; buyer bigint;
                BEGIN
                    IF what = 'pages' THEN
                        DELETE FROM public.landing_pages p WHERE p.id = which AND p.binned_at IS NOT NULL;
                    ELSIF what = 'orders' THEN
                        DELETE FROM public.orders o WHERE o.id = which AND o.binned_at IS NOT NULL RETURNING o.customer_id INTO buyer;
                        -- What is known about a buyer goes with the last order.
                        BEGIN
                            DELETE FROM public.customers c WHERE c.id = buyer AND NOT EXISTS (SELECT 1 FROM public.orders o WHERE o.customer_id = c.id);
                        EXCEPTION WHEN foreign_key_violation OR restrict_violation THEN
                            NULL; -- Has ordered again in this very moment.
                        END;
                    ELSIF what = 'products' THEN
                        IF NOT public.in_no_book(which) THEN
                            RETURN NULL;
                        END IF;
                        SELECT coalesce(array_agg(f.path), '{}') INTO paths FROM public.product_photos f WHERE f.product_id = which;
                        BEGIN
                            DELETE FROM public.products p WHERE p.id = which AND p.binned_at IS NOT NULL;
                        EXCEPTION WHEN foreign_key_violation OR restrict_violation THEN
                            RETURN NULL;
                        END;
                        IF NOT FOUND THEN
                            RETURN NULL;
                        END IF;
                    END IF;
                    RETURN paths;
                END $$;

            -- For the clock: everything that has been in a bin for thirty days.
            CREATE OR REPLACE FUNCTION forget_binned(most integer) RETURNS SETOF text
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE one record;
                BEGIN
                    -- Not locked here: each one is looked at again when it is deleted, so what was just brought back stays.
                    FOR one IN
                        (SELECT 'orders' AS what, o.id FROM public.orders o WHERE o.binned_at <= now() - interval '30 days' ORDER BY o.binned_at LIMIT most)
                        UNION ALL
                        (SELECT 'pages', p.id FROM public.landing_pages p WHERE p.binned_at <= now() - interval '30 days' ORDER BY p.binned_at LIMIT most)
                        UNION ALL
                        (SELECT 'products', p.id FROM public.products p WHERE p.binned_at <= now() - interval '30 days' AND public.in_no_book(p.id) ORDER BY p.binned_at LIMIT most)
                    LOOP
                        RETURN QUERY SELECT unnest(public.drop_binned(one.what, one.id));
                    END LOOP;
                END $$;

            -- For the owner who does not want to wait. FALSE = it stays in the books and is only out of sight.
            CREATE OR REPLACE FUNCTION empty_from_bin(what text, which bigint, OUT gone boolean, OUT paths text[])
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE there boolean;
                BEGIN
                    CASE what
                        WHEN 'orders' THEN SELECT true INTO there FROM public.orders t WHERE t.id = which AND t.shop_id = public.current_shop() AND t.binned_at IS NOT NULL FOR UPDATE;
                        WHEN 'pages' THEN SELECT true INTO there FROM public.landing_pages t WHERE t.id = which AND t.shop_id = public.current_shop() AND t.binned_at IS NOT NULL FOR UPDATE;
                        WHEN 'products' THEN SELECT true INTO there FROM public.products t WHERE t.id = which AND t.shop_id = public.current_shop() AND t.binned_at IS NOT NULL FOR UPDATE;
                    END CASE;
                    IF there IS NULL THEN
                        RAISE EXCEPTION 'Not in the bin of this shop' USING ERRCODE = 'PS404';
                    END IF;
                    paths := public.drop_binned(what, which);
                    gone := paths IS NOT NULL;
                    IF NOT gone THEN
                        UPDATE public.products p SET binned_at = least(p.binned_at, now() - interval '31 days') WHERE p.id = which;
                    END IF;
                END $$;

            REVOKE ALL ON FUNCTION product_to_bin(), product_out_of_bin(), order_to_bin(), in_no_book(bigint), drop_binned(text, bigint), forget_binned(integer), empty_from_bin(text, bigint) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION forget_binned(integer), empty_from_bin(text, bigint) TO poshora_app;
            GRANT UPDATE (binned_at) ON orders TO poshora_app;
        SQL);
    }

    public function down(): void
    {
        OlderVersion::refuseIfDailyTools();

        DB::unprepared(<<<'SQL'
            DROP FUNCTION empty_from_bin(text, bigint), forget_binned(integer), drop_binned(text, bigint), in_no_book(bigint);
            DROP TRIGGER to_bin ON orders;
            DROP TRIGGER to_bin ON products;
            DROP TRIGGER out_of_bin ON stock_levels;
            DROP FUNCTION order_to_bin(), product_to_bin(), product_out_of_bin();
            DROP INDEX landing_pages_slug_once;
            ALTER TABLE landing_pages ADD CONSTRAINT landing_pages_shop_id_slug_unique UNIQUE (shop_id, slug);
            DROP INDEX orders_shop_id_state_id_index;
            CREATE INDEX orders_shop_id_state_id_index ON orders (shop_id, state, id);
            ALTER TABLE products DROP COLUMN binned_at;
            ALTER TABLE landing_pages DROP COLUMN binned_at;
            ALTER TABLE orders DROP COLUMN binned_at;
        SQL);
    }
};
