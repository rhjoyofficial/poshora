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
        // Who may answer in our name. The website can only read this: a person is added on the server.
        Schema::create('support_people', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
        });

        Schema::create('help_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->boolean('from_us');
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('by_name', 80)->nullable();
            $table->string('body', 2000)->nullable();
            $table->string('photo', 40)->nullable()->unique();
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('seen_at')->nullable();
            $table->boolean('done')->default(false);
            $table->index(['shop_id', 'id']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE help_messages ADD CONSTRAINT help_messages_says CHECK (coalesce(btrim(body), '') <> '' OR photo IS NOT NULL);
            ALTER TABLE help_messages ADD CONSTRAINT help_messages_done CHECK (NOT (done AND from_us));
            CREATE INDEX help_messages_unread ON help_messages (shop_id) WHERE from_us AND seen_at IS NULL;

            CREATE OR REPLACE FUNCTION is_support() RETURNS boolean
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT EXISTS (SELECT FROM public.support_people p WHERE p.user_id = public.current_person()) $$;

            CREATE OR REPLACE FUNCTION add_help_message() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF NEW.shop_id IS DISTINCT FROM public.current_shop() THEN
                        RAISE EXCEPTION 'Not this shop' USING ERRCODE = 'PS404';
                    END IF;
                    IF NEW.from_us AND NOT public.is_support() THEN
                        RAISE EXCEPTION 'Only our own people answer' USING ERRCODE = '42501';
                    END IF;
                    IF NOT NEW.from_us AND NOT EXISTS (
                        SELECT FROM public.shop_members m WHERE m.shop_id = NEW.shop_id AND m.user_id = public.current_person() AND m.status = 'active'
                    ) THEN
                        RAISE EXCEPTION 'Only people of the shop ask' USING ERRCODE = '42501';
                    END IF;
                    NEW.user_id := public.current_person();
                    NEW.created_at := clock_timestamp();
                    NEW.seen_at := NULL;
                    NEW.done := false;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER add BEFORE INSERT ON help_messages FOR EACH ROW EXECUTE FUNCTION add_help_message();

            CREATE OR REPLACE FUNCTION mark_help_message() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF NEW.done AND NOT OLD.done AND NOT public.is_support() THEN
                        RAISE EXCEPTION 'Only our own people close a question' USING ERRCODE = '42501';
                    END IF;
                    NEW.done := OLD.done OR NEW.done;
                    NEW.seen_at := coalesce(OLD.seen_at, CASE WHEN NEW.seen_at IS NOT NULL THEN clock_timestamp() END);
                    RETURN NEW;
                END $$;
            CREATE TRIGGER mark BEFORE UPDATE ON help_messages FOR EACH ROW EXECUTE FUNCTION mark_help_message();

            -- The only look across shops: the last word of each talk. Those who wait come first, the longest wait on top.
            CREATE OR REPLACE FUNCTION help_talks(most integer) RETURNS TABLE (shop_id bigint, name text, slug text, body text, photo boolean, at timestamptz, waiting boolean)
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$
                    SELECT s.id, s.name::text, s.slug::text, left(l.body, 140), l.photo IS NOT NULL, l.created_at, NOT (l.from_us OR l.done) AS w
                      FROM (SELECT DISTINCT ON (h.shop_id) h.* FROM public.help_messages h ORDER BY h.shop_id, h.id DESC) l
                      JOIN public.shops s ON s.id = l.shop_id
                     WHERE public.is_support()
                     ORDER BY w DESC, CASE WHEN NOT (l.from_us OR l.done) THEN l.created_at END, l.created_at DESC
                     LIMIT least(most, 200)
                $$;

            REVOKE ALL ON FUNCTION is_support(), help_talks(integer), add_help_message(), mark_help_message() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION is_support(), help_talks(integer) TO poshora_app;
            REVOKE ALL ON support_people FROM poshora_app;
            ALTER TABLE help_messages ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON help_messages USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            GRANT SELECT, INSERT ON help_messages TO poshora_app;
            GRANT UPDATE (seen_at, done) ON help_messages TO poshora_app;
            GRANT USAGE ON SEQUENCE help_messages_id_seq TO poshora_app;
        SQL);
    }

    public function down(): void
    {
        OlderVersion::refuseIfUsed(['help_messages']);

        DB::unprepared(<<<'SQL'
            DROP FUNCTION help_talks(integer);
            DROP TABLE help_messages;
            DROP FUNCTION add_help_message(), mark_help_message(), is_support();
            DROP TABLE support_people;
        SQL);
    }
};
