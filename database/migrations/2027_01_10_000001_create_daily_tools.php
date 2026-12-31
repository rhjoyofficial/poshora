<?php

use App\Support\OlderVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['tags', 'order_tags', 'followups'];

    public function up(): void
    {
        Schema::table('shop_fronts', function (Blueprint $table) {
            // Which finer states the owner wants, and whether the checkout asks for a second number.
            $table->jsonb('marks')->default('[]');
            $table->boolean('ask_phone2')->default(false);
        });

        Schema::table('orders', function (Blueprint $table) {
            // What is going on inside a step. It moves no goods and no money.
            $table->string('mark', 12)->nullable();
            $table->string('phone2', 14)->nullable();
        });

        Schema::table('shops', function (Blueprint $table) {
            // What the owner took out of the menu. It hides, it does not lock.
            $table->jsonb('menus_off')->default('[]');
        });

        Schema::table('variants', function (Blueprint $table) {
            $table->unsignedSmallInteger('grams')->nullable();
        });

        Schema::create('tags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 10);
            $table->string('name', 30);
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['shop_id', 'kind', 'id']);
        });

        Schema::create('order_tags', function (Blueprint $table) {
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('tag_id');
            $table->string('kind', 10)->default('order');
            $table->primary(['order_id', 'tag_id']);
            $table->foreign(['shop_id', 'order_id'])->references(['shop_id', 'id'])->on('orders')->cascadeOnDelete();
            $table->foreign(['shop_id', 'kind', 'tag_id'])->references(['shop_id', 'kind', 'id'])->on('tags')->cascadeOnDelete();
            $table->index(['shop_id', 'tag_id', 'order_id']);
        });

        // One date for an order. When it is done the row goes, the history keeps the line.
        Schema::create('followups', function (Blueprint $table) {
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('order_id')->primary();
            $table->date('due_on');
            $table->string('note', 200)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('by_name', 80)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign(['shop_id', 'order_id'])->references(['shop_id', 'id'])->on('orders')->cascadeOnDelete();
            $table->index(['shop_id', 'due_on']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE shop_fronts ADD CONSTRAINT fronts_marks CHECK (jsonb_typeof(marks) = 'array' AND marks <@ '["no_answer","busy","hold","coming_back","missing"]'::jsonb);
            ALTER TABLE orders ADD CONSTRAINT orders_mark CHECK (mark IS NULL
                OR (mark IN ('no_answer','busy','hold') AND state IN ('new','confirmed'))
                OR (mark IN ('coming_back','missing') AND state = 'sent'));
            ALTER TABLE orders ADD CONSTRAINT orders_phone2 CHECK (phone2 ~ '^\+8801[3-9][0-9]{8}$' AND phone2 <> phone);
            CREATE INDEX orders_phone2 ON orders (shop_id, phone2) WHERE phone2 IS NOT NULL;
            -- Two ways to write one address give one key. A short one says too little to join two orders.
            ALTER TABLE orders ADD COLUMN address_key char(32) GENERATED ALWAYS AS (
                CASE WHEN length(regexp_replace(address, '[\s[:punct:]।]', '', 'g')) >= 12
                    THEN md5(area || regexp_replace(translate(lower(address), '০১২৩৪৫৬৭৮৯', '0123456789'), '[\s[:punct:]।]', '', 'g')) END) STORED;
            CREATE INDEX orders_address ON orders (shop_id, address_key) WHERE address_key IS NOT NULL;
            ALTER TABLE shops ADD CONSTRAINT shops_menus CHECK (jsonb_typeof(menus_off) = 'array'
                AND menus_off <@ '["products","stock","customers","couriers","returns","payouts","purchases","accounts","offers","look","staff"]'::jsonb);
            ALTER TABLE variants ADD CONSTRAINT variants_grams CHECK (grams BETWEEN 1 AND 30000);
            CREATE INDEX orders_mark ON orders (shop_id, mark) WHERE mark IS NOT NULL;
            ALTER TABLE tags ADD CONSTRAINT tags_kind CHECK (kind IN ('order','product'));
            ALTER TABLE tags ADD CONSTRAINT tags_name CHECK (name <> '' AND name = btrim(name));
            CREATE UNIQUE INDEX tags_one_name ON tags (shop_id, kind, lower(name));
            ALTER TABLE order_tags ADD CONSTRAINT order_tags_kind CHECK (kind = 'order');
            CREATE TRIGGER stamp BEFORE INSERT OR UPDATE ON followups FOR EACH ROW EXECUTE FUNCTION stamp_order_event();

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
                        -- What was said about the last step is over with it.
                        NEW.mark := NULL;
                    ELSIF NEW.mark IS NOT NULL AND NEW.mark IS DISTINCT FROM OLD.mark
                        AND NOT EXISTS (SELECT 1 FROM public.shop_fronts f WHERE f.shop_id = NEW.shop_id AND f.marks @> to_jsonb(NEW.mark::text)) THEN
                        RAISE EXCEPTION 'This shop does not use that mark' USING ERRCODE = 'PS006';
                    END IF;

                    -- What was agreed with the buyer stands still once the parcel is made.
                    IF OLD.state NOT IN ('new','confirmed') AND
                       (NEW.name, NEW.phone, NEW.phone2, NEW.address, NEW.area, NEW.customer_id, NEW.subtotal, NEW.discount, NEW.lowered, NEW.delivery)
                       IS DISTINCT FROM
                       (OLD.name, OLD.phone, OLD.phone2, OLD.address, OLD.area, OLD.customer_id, OLD.subtotal, OLD.discount, OLD.lowered, OLD.delivery) THEN
                        RAISE EXCEPTION 'This order is closed for changes' USING ERRCODE = 'PS006';
                    END IF;

                    NEW.version := OLD.version + 1;
                    NEW.updated_at := clock_timestamp();
                    RETURN NEW;
                END $$;
        SQL);

        foreach (self::TABLES as $table) {
            DB::unprepared("
                ALTER TABLE $table ENABLE ROW LEVEL SECURITY;
                CREATE POLICY own_shop ON $table USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            ");
        }

        DB::unprepared(<<<'SQL'
            GRANT SELECT, INSERT, DELETE ON tags, order_tags, followups TO poshora_app;
            GRANT UPDATE (name) ON tags TO poshora_app;
            GRANT UPDATE (due_on, note, by_name) ON followups TO poshora_app;
            GRANT UPDATE (mark, phone2) ON orders TO poshora_app;
            GRANT UPDATE (grams) ON variants TO poshora_app;
            GRANT USAGE ON SEQUENCE tags_id_seq TO poshora_app;
        SQL);
    }

    public function down(): void
    {
        OlderVersion::refuseIfDailyTools();

        DB::unprepared(<<<'SQL'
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
            DROP TABLE followups;
            DROP TABLE order_tags;
            DROP TABLE tags;
            ALTER TABLE orders DROP COLUMN mark, DROP COLUMN phone2, DROP COLUMN address_key;
            ALTER TABLE shops DROP COLUMN menus_off;
            ALTER TABLE variants DROP COLUMN grams;
            ALTER TABLE shop_fronts DROP COLUMN marks, DROP COLUMN ask_phone2;
        SQL);
    }
};
