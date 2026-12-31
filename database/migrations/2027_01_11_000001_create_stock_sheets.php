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
        // What stands under the bars of a size: from the maker, or one of ours.
        Schema::table('variants', fn (Blueprint $table) => $table->string('barcode', 48)->nullable());

        Schema::create('stock_sheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            // Null: the whole shop.
            $table->unsignedBigInteger('category_id')->nullable();
            $table->string('category', 80)->nullable();
            $table->string('state', 10)->default('open');
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('by_name', 80)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('ended_at')->nullable();
            $table->unique(['shop_id', 'id']);
        });

        Schema::create('stock_sheet_counts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('sheet_id');
            $table->unsignedBigInteger('variant_id');
            // One phone or scanner. It always sends its own whole number, so a message that comes twice counts once.
            $table->uuid('hand');
            $table->integer('pieces');
            // What the book said when this hand began with this size.
            $table->integer('book')->default(0);
            // What this hand had when somebody counted the size anew: only what it finds after that is added.
            $table->integer('before')->default(0);
            // One number for the whole size, typed by a person who looked again.
            $table->boolean('whole')->default(false);
            // Taken off the sheet. The phone still knows its old number, and only what it finds from here on counts.
            $table->boolean('off')->default(false);
            // The sign of the number that was typed last. The same sign once more is the same number, sent twice.
            $table->uuid('typed')->nullable();
            $table->string('by_name', 80)->nullable();
            // With parts of a second: who began first is asked by it.
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->foreign(['shop_id', 'sheet_id'])->references(['shop_id', 'id'])->on('stock_sheets')->cascadeOnDelete();
            $table->foreign(['shop_id', 'variant_id'])->references(['shop_id', 'id'])->on('variants')->cascadeOnDelete();
            $table->unique(['sheet_id', 'variant_id', 'hand']);
            $table->index(['shop_id', 'variant_id']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE variants ADD CONSTRAINT variants_barcode CHECK (barcode ~ '^[A-Za-z0-9._/+-]{3,48}$');
            CREATE UNIQUE INDEX variants_barcode_once ON variants (shop_id, upper(barcode)) WHERE barcode IS NOT NULL;

            ALTER TABLE stock_sheets ADD CONSTRAINT stock_sheets_state CHECK (state IN ('open','closed','left') AND (state = 'open') = (ended_at IS NULL));
            -- Two sheets at once would each put the same difference right.
            CREATE UNIQUE INDEX stock_sheets_one_open ON stock_sheets (shop_id) WHERE state = 'open';
            ALTER TABLE stock_sheet_counts ADD CONSTRAINT stock_sheet_counts_pieces CHECK (pieces BETWEEN 0 AND 1000000 AND before BETWEEN 0 AND 1000000);

            CREATE OR REPLACE FUNCTION end_stock_sheet() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF OLD.state <> 'open' THEN
                        RAISE EXCEPTION 'This sheet is ended' USING ERRCODE = 'PS006';
                    END IF;
                    NEW.ended_at := CASE WHEN NEW.state = 'open' THEN NULL ELSE clock_timestamp() END;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER ends BEFORE UPDATE ON stock_sheets FOR EACH ROW EXECUTE FUNCTION end_stock_sheet();

            CREATE OR REPLACE FUNCTION write_stock_count() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE one record := CASE WHEN TG_OP = 'DELETE' THEN OLD ELSE NEW END; now_is text;
                BEGIN
                    -- Shared: many hands count at once, and only the end of the sheet waits for them. A sheet that is
                    -- not there any more is one that goes with its shop.
                    SELECT s.state INTO now_is FROM public.stock_sheets s WHERE s.id = one.sheet_id AND s.shop_id = one.shop_id FOR SHARE;
                    IF now_is <> 'open' THEN
                        RAISE EXCEPTION 'This sheet is ended' USING ERRCODE = 'PS006';
                    END IF;
                    IF TG_OP = 'DELETE' THEN
                        RETURN OLD;
                    END IF;
                    IF TG_OP = 'UPDATE' AND OLD.off AND NEW.off AND NEW.pieces <> OLD.pieces THEN
                        NEW.off := false;
                    END IF;
                    -- A hand that had nothing of its own on the sheet, and finds something now, begins now.
                    IF TG_OP = 'INSERT' OR (OLD.off AND NOT NEW.off) OR (OLD.pieces <= OLD.before AND NEW.pieces > NEW.before) THEN
                        SELECT l.on_hand INTO NEW.book FROM public.stock_levels l WHERE l.variant_id = NEW.variant_id AND l.shop_id = NEW.shop_id;
                        IF NOT FOUND THEN
                            RAISE EXCEPTION 'No such variant in this shop' USING ERRCODE = 'PS404';
                        END IF;
                        NEW.created_at := clock_timestamp();
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER writes BEFORE INSERT OR UPDATE OR DELETE ON stock_sheet_counts FOR EACH ROW EXECUTE FUNCTION write_stock_count();

            -- Pieces of a size that no page shows any more would be worth money that nobody sees. What a buyer sends back still comes in.
            CREATE OR REPLACE FUNCTION only_sizes_in_use() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF EXISTS (SELECT 1 FROM public.variants v WHERE v.id = NEW.variant_id AND v.shop_id = NEW.shop_id AND NOT v.active) THEN
                        RAISE EXCEPTION 'This size is out of use' USING ERRCODE = 'PS012';
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER in_use BEFORE INSERT ON stock_moves FOR EACH ROW
                WHEN (NEW.change > 0 AND NEW.kind IN ('opening','bought','corrected')) EXECUTE FUNCTION only_sizes_in_use();
            CREATE OR REPLACE FUNCTION lock_stock_levels(ids bigint[]) RETURNS void
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    PERFORM 1 FROM public.stock_levels l WHERE l.variant_id = ANY (ids) AND l.shop_id = public.current_shop() ORDER BY l.variant_id FOR UPDATE;
                END $$;
            REVOKE ALL ON FUNCTION end_stock_sheet(), write_stock_count(), only_sizes_in_use(), lock_stock_levels(bigint[]) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION lock_stock_levels(bigint[]) TO poshora_app;

            ALTER TABLE stock_sheets ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON stock_sheets USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            ALTER TABLE stock_sheet_counts ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON stock_sheet_counts USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            GRANT SELECT, INSERT, UPDATE (state) ON stock_sheets TO poshora_app;
            GRANT SELECT, INSERT, DELETE, UPDATE (pieces, before, off, typed) ON stock_sheet_counts TO poshora_app;
            GRANT USAGE ON SEQUENCE stock_sheets_id_seq, stock_sheet_counts_id_seq TO poshora_app;
            GRANT UPDATE (barcode) ON variants TO poshora_app;
        SQL);
    }

    public function down(): void
    {
        OlderVersion::refuseIfUsed(['stock_sheets']);
        OlderVersion::refuseIfBarcodes();

        Schema::dropIfExists('stock_sheet_counts');
        Schema::dropIfExists('stock_sheets');
        DB::unprepared('DROP TRIGGER in_use ON stock_moves; DROP FUNCTION end_stock_sheet(), write_stock_count(), only_sizes_in_use(), lock_stock_levels(bigint[]);');
        Schema::table('variants', fn (Blueprint $table) => $table->dropColumn('barcode'));
    }
};
