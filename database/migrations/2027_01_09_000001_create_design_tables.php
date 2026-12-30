<?php

use App\Support\OlderVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['shop_pages', 'design_versions', 'design_turns', 'design_offers', 'shop_credits', 'credit_moves'];

    public function up(): void
    {
        Schema::table('shop_fronts', function (Blueprint $table) {
            // Null: the colour of the look.
            $table->string('colour', 7)->nullable();
            $table->jsonb('sections')->default('[{"id": "main", "kind": "main", "goods": {"which": "newest", "category": null, "products": [], "many": 9}}]');
        });

        // The own pages of a shop that buyers can open now.
        Schema::create('shop_pages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->smallInteger('position');
            $table->string('address', 40);
            $table->string('title', 80);
            $table->text('text');
            $table->boolean('foot');
            $table->unique(['shop_id', 'address']);
        });

        // Every design as it went live, whole. Nothing here is ever changed.
        Schema::create('design_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('by_name', 80)->nullable();
            $table->string('sign', 32);
            $table->jsonb('design');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['shop_id', 'id']);
        });

        // One row for each thing that was asked for or done by hand. The newest open one with a draft is the draft.
        Schema::create('design_turns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('by_name', 80);
            $table->string('way', 10);
            $table->string('said', 500)->nullable();
            $table->jsonb('photo')->nullable();
            $table->string('state', 10)->default('waiting');
            // What we said back: lines of our own text with what to put in them.
            $table->jsonb('answer')->default('[]');
            $table->jsonb('draft')->nullable();
            // What was live when this draft began.
            $table->string('base', 32);
            $table->smallInteger('used')->default(0);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('ended_at')->nullable();
            // It went live or was thrown away.
            $table->timestampTz('closed_at')->nullable();
            $table->unique(['shop_id', 'id']);
        });

        // A price, a stock or a "show" that waits for a yes.
        Schema::create('design_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('turn_id');
            $table->string('kind', 10);
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->bigInteger('before')->nullable();
            $table->bigInteger('after')->nullable();
            $table->string('state', 10)->default('open');
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('ended_at')->nullable();
            $table->foreign(['shop_id', 'turn_id'])->references(['shop_id', 'id'])->on('design_turns')->cascadeOnDelete();
            $table->foreign(['shop_id', 'product_id'])->references(['shop_id', 'id'])->on('products')->cascadeOnDelete();
            $table->foreign(['shop_id', 'variant_id'])->references(['shop_id', 'id'])->on('variants')->cascadeOnDelete();
        });

        Schema::create('shop_credits', function (Blueprint $table) {
            $table->unsignedBigInteger('shop_id')->primary();
            $table->foreign('shop_id')->references('id')->on('shops')->cascadeOnDelete();
            $table->integer('balance')->default(0);
        });

        Schema::create('credit_moves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('turn_id')->nullable();
            $table->string('kind', 10);
            $table->integer('amount');
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign(['shop_id', 'turn_id'])->references(['shop_id', 'id'])->on('design_turns')->cascadeOnDelete();
            $table->index(['shop_id', 'id']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE writings DROP CONSTRAINT writings_kind_check, ADD CONSTRAINT writings_kind_check CHECK (kind IN ('product', 'shop', 'design'));
            ALTER TABLE shop_fronts ADD CONSTRAINT fronts_colour CHECK (colour ~ '^#[0-9a-f]{6}$');
            ALTER TABLE shop_fronts ADD CONSTRAINT fronts_sections CHECK (jsonb_typeof(sections) = 'array' AND jsonb_array_length(sections) BETWEEN 1 AND 12);
            ALTER TABLE shop_pages ADD CONSTRAINT pages_address CHECK (address ~ '^[a-z0-9]+(-[a-z0-9]+)*$');
            ALTER TABLE shop_pages ADD CONSTRAINT pages_text CHECK (char_length(text) BETWEEN 1 AND 5000 AND title <> '');
            ALTER TABLE design_turns ADD CONSTRAINT turns_way CHECK (way IN ('chat','hand','back') AND (way = 'chat') = (said IS NOT NULL));
            ALTER TABLE design_turns ADD CONSTRAINT turns_state CHECK (state IN ('waiting','working','done','failed','undone') AND (state IN ('waiting','working')) = (ended_at IS NULL));
            ALTER TABLE design_turns ADD CONSTRAINT turns_closed CHECK (closed_at IS NULL OR ended_at IS NOT NULL);
            ALTER TABLE design_turns ADD CONSTRAINT turns_used CHECK (used >= 0);
            ALTER TABLE design_offers ADD CONSTRAINT offers_kind CHECK (kind IN ('price','offer','show','stock')
                AND (kind = 'show') = (variant_id IS NULL) AND (kind = 'offer' OR after IS NOT NULL) AND (after IS NULL OR after BETWEEN 0 AND 100000000000));
            ALTER TABLE design_offers ADD CONSTRAINT offers_state CHECK (state IN ('open','done','left') AND (state = 'open') = (ended_at IS NULL));
            ALTER TABLE shop_credits ADD CONSTRAINT credits_never_under_zero CHECK (balance >= 0);
            ALTER TABLE credit_moves ADD CONSTRAINT credits_kind CHECK (CASE kind
                WHEN 'start' THEN amount BETWEEN 0 AND 10000 AND turn_id IS NULL
                WHEN 'held' THEN amount BETWEEN -1000 AND -1 AND turn_id IS NOT NULL
                WHEN 'back' THEN amount BETWEEN 1 AND 1000 AND turn_id IS NOT NULL
                ELSE false END);

            -- One wish at a time for a shop, so two of them never build on the same draft.
            CREATE UNIQUE INDEX turns_one_at_a_time ON design_turns (shop_id) WHERE state IN ('waiting','working');
            CREATE INDEX turns_open ON design_turns (shop_id, id) WHERE closed_at IS NULL;
            CREATE INDEX offers_open ON design_offers (turn_id);
            CREATE UNIQUE INDEX credits_start_once ON credit_moves (shop_id) WHERE kind = 'start';
            CREATE UNIQUE INDEX credits_once_a_turn ON credit_moves (turn_id, kind) WHERE turn_id IS NOT NULL;

            CREATE OR REPLACE FUNCTION move_credits() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF NEW.shop_id IS DISTINCT FROM public.current_shop() THEN
                        RAISE EXCEPTION 'No such shop' USING ERRCODE = 'PS404';
                    END IF;
                    INSERT INTO public.shop_credits (shop_id) VALUES (NEW.shop_id) ON CONFLICT DO NOTHING;
                    -- The lock on this row puts everybody in a line.
                    UPDATE public.shop_credits c SET balance = c.balance + NEW.amount WHERE c.shop_id = NEW.shop_id;
                    IF NEW.kind = 'back' AND NEW.amount > coalesce((SELECT -m.amount FROM public.credit_moves m WHERE m.turn_id = NEW.turn_id AND m.kind = 'held'), 0) THEN
                        RAISE EXCEPTION 'More comes back than was held' USING ERRCODE = 'PS009';
                    END IF;
                    NEW.user_id := public.current_person();
                    NEW.created_at := clock_timestamp();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER move BEFORE INSERT ON credit_moves FOR EACH ROW EXECUTE FUNCTION move_credits();

            -- What ended does not begin again, and what went live or was thrown away stays as it was.
            CREATE OR REPLACE FUNCTION move_turn() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF OLD.closed_at IS NOT NULL OR (OLD.ended_at IS NOT NULL AND (OLD.used, OLD.draft, OLD.answer) IS DISTINCT FROM (NEW.used, NEW.draft, NEW.answer)) OR (OLD.state <> NEW.state AND NOT (
                        (OLD.state = 'waiting' AND NEW.state IN ('working','failed'))
                        OR (OLD.state = 'working' AND NEW.state IN ('done','failed'))
                        OR (OLD.state = 'done' AND NEW.state = 'undone'))) THEN
                        RAISE EXCEPTION 'This turn is over' USING ERRCODE = 'PS006';
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER move BEFORE UPDATE ON design_turns FOR EACH ROW EXECUTE FUNCTION move_turn();

            CREATE OR REPLACE FUNCTION end_offer() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF OLD.state <> 'open' OR NEW.state = 'open' THEN
                        RAISE EXCEPTION 'This was answered already' USING ERRCODE = 'PS006';
                    END IF;
                    NEW.user_id := public.current_person();
                    NEW.ended_at := clock_timestamp();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER finish BEFORE UPDATE ON design_offers FOR EACH ROW EXECUTE FUNCTION end_offer();

            CREATE OR REPLACE FUNCTION stamp_version() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    NEW.user_id := public.current_person();
                    NEW.created_at := clock_timestamp();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER stamp BEFORE INSERT ON design_versions FOR EACH ROW EXECUTE FUNCTION stamp_version();

            -- A worker that was switched off leaves its wish behind. It ends as failed and costs nothing.
            CREATE OR REPLACE FUNCTION wake_designs() RETURNS void
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE t record;
                BEGIN
                    FOR t IN SELECT d.id, d.shop_id, -m.amount AS held FROM public.design_turns d
                             LEFT JOIN public.credit_moves m ON m.turn_id = d.id AND m.kind = 'held'
                             WHERE d.state IN ('waiting','working') AND d.created_at < clock_timestamp() - interval '5 minutes'
                             ORDER BY d.id FOR UPDATE OF d SKIP LOCKED LOOP
                        UPDATE public.design_turns SET state = 'failed', answer = '[{"say": "failed.away"}]', ended_at = clock_timestamp() WHERE id = t.id;
                        IF t.held IS NOT NULL THEN
                            PERFORM set_config('app.shop_id', t.shop_id::text, true);
                            INSERT INTO public.credit_moves (shop_id, turn_id, kind, amount) VALUES (t.shop_id, t.id, 'back', t.held);
                        END IF;
                    END LOOP;
                    PERFORM set_config('app.shop_id', '', true);
                END $$;

            REVOKE ALL ON FUNCTION move_credits(), move_turn(), end_offer(), stamp_version(), wake_designs() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION wake_designs() TO poshora_app;
            GRANT SELECT, INSERT, UPDATE, DELETE ON shop_pages TO poshora_app;
            GRANT SELECT, INSERT ON design_versions, design_turns, design_offers, credit_moves TO poshora_app;
            GRANT UPDATE (state, answer, draft, used, ended_at, closed_at) ON design_turns TO poshora_app;
            GRANT UPDATE (state) ON design_offers TO poshora_app;
            GRANT SELECT ON shop_credits TO poshora_app;
            GRANT USAGE ON SEQUENCE shop_pages_id_seq, design_versions_id_seq, design_turns_id_seq, design_offers_id_seq, credit_moves_id_seq TO poshora_app;
        SQL);

        foreach (self::TABLES as $table) {
            DB::unprepared("
                ALTER TABLE $table ENABLE ROW LEVEL SECURITY;
                CREATE POLICY own_shop ON $table USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            ");
        }
    }

    public function down(): void
    {
        OlderVersion::refuseIfUsed(OlderVersion::DESIGNS);

        foreach (array_reverse(self::TABLES) as $table) {
            Schema::drop($table);
        }
        DB::unprepared('DROP FUNCTION move_credits(), move_turn(), end_offer(), stamp_version(), wake_designs();');
        DB::unprepared("DELETE FROM writings WHERE kind = 'design';
            ALTER TABLE writings DROP CONSTRAINT writings_kind_check, ADD CONSTRAINT writings_kind_check CHECK (kind IN ('product', 'shop'));");
        Schema::table('shop_fronts', fn (Blueprint $table) => $table->dropColumn(['colour', 'sections']));
    }
};
