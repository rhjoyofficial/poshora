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
        Schema::table('tags', function (Blueprint $table) {
            // Buyers see a tag only when the seller says so.
            $table->boolean('shown')->default(false);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->timestampTz('first_live_at')->nullable();
        });

        Schema::create('product_tags', function (Blueprint $table) {
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('tag_id');
            $table->string('kind', 10)->default('product');
            $table->primary(['product_id', 'tag_id']);
            $table->foreign(['shop_id', 'product_id'])->references(['shop_id', 'id'])->on('products')->cascadeOnDelete();
            $table->foreign(['shop_id', 'kind', 'tag_id'])->references(['shop_id', 'kind', 'id'])->on('tags')->cascadeOnDelete();
            $table->index(['shop_id', 'tag_id', 'product_id']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE tags ADD CONSTRAINT tags_shown CHECK (NOT shown OR kind = 'product');
            ALTER TABLE product_tags ADD CONSTRAINT product_tags_kind CHECK (kind = 'product');
            UPDATE products SET first_live_at = coalesce(created_at, now()) WHERE status = 'live';
            CREATE INDEX products_first_live ON products (shop_id, first_live_at) WHERE status = 'live';
            CREATE INDEX variants_on_offer ON variants (shop_id, product_id) WHERE active AND offer_price IS NOT NULL;

            -- The day a product came into the shop is written once. Hiding and showing it again does not make it new.
            CREATE OR REPLACE FUNCTION first_live() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF TG_OP = 'UPDATE' AND OLD.first_live_at IS NOT NULL AND NEW.first_live_at IS NULL THEN
                        NEW.first_live_at := OLD.first_live_at;
                    END IF;
                    IF NEW.status = 'live' AND NEW.first_live_at IS NULL THEN
                        NEW.first_live_at := clock_timestamp();
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER first_live BEFORE INSERT OR UPDATE ON products FOR EACH ROW EXECUTE FUNCTION first_live();

            ALTER TABLE product_tags ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON product_tags USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            GRANT SELECT, INSERT, DELETE ON product_tags TO poshora_app;
            GRANT UPDATE (shown) ON tags TO poshora_app;
        SQL);
    }

    public function down(): void
    {
        OlderVersion::refuseIfUsed(['product_tags']);

        DB::unprepared(<<<'SQL'
            DROP TRIGGER first_live ON products;
            DROP FUNCTION first_live();
            DROP TABLE product_tags;
            DROP INDEX variants_on_offer;
            ALTER TABLE products DROP COLUMN first_live_at;
            ALTER TABLE tags DROP COLUMN shown;
        SQL);
    }
};
