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
        Schema::create('imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('source', 8);
            // The address of the site, or the name of the file.
            $table->string('place', 300);
            $table->string('state', 10)->default('reading');
            // Why it stopped or is not whole, in our own short words.
            $table->string('why', 20)->nullable();
            $table->boolean('live')->default(false);
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            // When the work last moved on. Silence for long means the worker is gone.
            $table->timestampTz('moved_at')->useCurrent();
            // Since when a worker has it. Empty while it waits for one.
            $table->timestampTz('turn_at')->nullable();
            $table->unique(['shop_id', 'id']);
            $table->index(['shop_id', 'created_at']);
        });

        Schema::create('import_rows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('import_id');
            $table->char('key', 64);
            $table->string('name', 120);
            $table->string('category', 60)->nullable();
            // What the other side said, and beside it what the seller changed.
            $table->jsonb('about');
            // What a person must settle before it can come.
            $table->string('ask', 8)->nullable();
            $table->boolean('twin_ok')->default(false);
            $table->boolean('skip')->default(false);
            $table->string('state', 8)->default('waiting');
            $table->string('fault', 200)->nullable();
            $table->smallInteger('photos_missed')->default(0);
            $table->unsignedBigInteger('product_id')->nullable();
            $table->foreign(['shop_id', 'import_id'])->references(['shop_id', 'id'])->on('imports')->cascadeOnDelete();
            $table->unique(['import_id', 'key']);
            $table->index(['import_id', 'state', 'id']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE imports ADD CONSTRAINT imports_source CHECK (source IN ('site','sheet'));
            ALTER TABLE imports ADD CONSTRAINT imports_state CHECK (state IN ('reading','ready','bringing','done','failed','left'));
            -- One at a time for a shop.
            CREATE UNIQUE INDEX imports_one_alive ON imports (shop_id) WHERE state IN ('reading','ready','bringing');
            ALTER TABLE import_rows ADD CONSTRAINT rows_ask CHECK (ask IN ('name','price','twice'));
            ALTER TABLE import_rows ADD CONSTRAINT rows_state CHECK (state IN ('waiting','here','failed'));
            ALTER TABLE import_rows ADD CONSTRAINT rows_size CHECK (octet_length(about::text) < 250000);
            -- A row that is a product now names it. This is what makes "once" true.
            ALTER TABLE import_rows ADD CONSTRAINT rows_here CHECK (state = 'here' OR product_id IS NULL);
            ALTER TABLE import_rows ADD CONSTRAINT rows_product FOREIGN KEY (shop_id, product_id) REFERENCES products (shop_id, id) ON DELETE SET NULL (product_id);
            CREATE UNIQUE INDEX rows_product_once ON import_rows (product_id) WHERE product_id IS NOT NULL;

            -- A row that came in stays as it is, whoever asks again.
            CREATE OR REPLACE FUNCTION keep_import_row() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF OLD.state = 'here' AND (NEW.state <> 'here' OR NEW.product_id IS NOT NULL AND NEW.product_id IS DISTINCT FROM OLD.product_id) THEN
                        RAISE EXCEPTION 'This row is a product already' USING ERRCODE = 'PS006';
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER keep BEFORE UPDATE ON import_rows FOR EACH ROW EXECUTE FUNCTION keep_import_row();

            -- The worker is gone: what was read can still be looked at, and what was coming can be asked for again.
            -- Work that has not had its turn yet is only waiting, and may wait much longer.
            CREATE OR REPLACE FUNCTION wake_imports() RETURNS void
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ UPDATE public.imports i SET why = 'stopped', moved_at = now(),
                             state = CASE WHEN EXISTS (SELECT 1 FROM public.import_rows r WHERE r.import_id = i.id) THEN 'ready' ELSE 'failed' END
                       WHERE i.state IN ('reading','bringing') AND i.moved_at < now() - CASE WHEN i.turn_at IS NULL THEN interval '6 hours' ELSE interval '20 minutes' END $$;

            CREATE OR REPLACE FUNCTION forget_imports() RETURNS void
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DELETE FROM public.imports i WHERE i.moved_at < now() - interval '30 days' $$;

            REVOKE ALL ON FUNCTION keep_import_row(), wake_imports(), forget_imports() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION wake_imports(), forget_imports() TO poshora_app;
            GRANT SELECT, INSERT ON imports TO poshora_app;
            GRANT UPDATE (state, why, live, moved_at, turn_at) ON imports TO poshora_app;
            GRANT SELECT, INSERT, UPDATE, DELETE ON import_rows TO poshora_app;
            GRANT USAGE ON SEQUENCE imports_id_seq, import_rows_id_seq TO poshora_app;
        SQL);

        foreach (['imports', 'import_rows'] as $table) {
            DB::unprepared("
                ALTER TABLE $table ENABLE ROW LEVEL SECURITY;
                CREATE POLICY own_shop ON $table USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            ");
        }
    }

    public function down(): void
    {
        OlderVersion::refuseIfImported();

        Schema::dropIfExists('import_rows');
        Schema::dropIfExists('imports');
        DB::unprepared('DROP FUNCTION keep_import_row(), wake_imports(), forget_imports();');
    }
};
