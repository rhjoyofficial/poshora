<?php

use App\Support\ChangeFunction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** What we give for the chat is given once to a person and ends after 90 days. After it the money of the shop is used. */
return new class extends Migration
{
    private const LINE = '-- The lock on this row puts everybody in a line.';

    private const START_ONCE = <<<'SQL'
        IF NEW.kind = 'start' THEN
                        PERFORM pg_advisory_xact_lock(hashtextextended('first credits ' || m.user_id, 0)) FROM public.shop_members m WHERE m.shop_id = NEW.shop_id AND m.role = 'owner';
                        IF public.had_credits() THEN
                            NEW.amount := 0;
                        ELSE
                            INSERT INTO public.start_given (user_id, what) SELECT m.user_id, 'credits' FROM public.shop_members m WHERE m.shop_id = NEW.shop_id AND m.role = 'owner' AND m.user_id IS NOT NULL ON CONFLICT DO NOTHING;
                        END IF;
                    END IF;
                    -- The lock on this row puts everybody in a line.
        SQL;

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            INSERT INTO start_given (user_id, what)
                SELECT DISTINCT m.user_id, 'credits' FROM shop_members m JOIN credit_moves c ON c.shop_id = m.shop_id AND c.kind = 'start' WHERE m.role = 'owner' AND m.user_id IS NOT NULL;

            CREATE OR REPLACE FUNCTION had_credits() RETURNS boolean
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT EXISTS (SELECT FROM public.shop_members m JOIN public.start_given g ON g.user_id = m.user_id AND g.what = 'credits' WHERE m.shop_id = public.current_shop() AND m.role = 'owner') $$;

            ALTER TABLE credit_moves DROP CONSTRAINT credits_kind;
            ALTER TABLE credit_moves ADD CONSTRAINT credits_kind CHECK (CASE kind
                WHEN 'start' THEN amount BETWEEN 0 AND 10000 AND turn_id IS NULL
                WHEN 'held' THEN amount BETWEEN -1000 AND -1 AND turn_id IS NOT NULL
                WHEN 'back' THEN amount BETWEEN 1 AND 1000 AND turn_id IS NOT NULL
                WHEN 'ended' THEN amount < 0 AND turn_id IS NULL
                ELSE false END);

            -- What comes back from a wish after that day ends on the next one.
            CREATE OR REPLACE FUNCTION end_free_credits() RETURNS void
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE c record;
                BEGIN
                    FOR c IN SELECT s.shop_id, s.balance FROM public.shop_credits s
                              WHERE s.balance > 0 AND EXISTS (SELECT FROM public.credit_moves m WHERE m.shop_id = s.shop_id AND m.kind = 'start' AND m.created_at < now() - interval '90 days')
                              ORDER BY s.shop_id FOR UPDATE OF s SKIP LOCKED LOOP
                        PERFORM set_config('app.shop_id', c.shop_id::text, true);
                        INSERT INTO public.credit_moves (shop_id, kind, amount) VALUES (c.shop_id, 'ended', -c.balance);
                    END LOOP;
                    PERFORM set_config('app.shop_id', '', true);
                END $$;

            REVOKE ALL ON FUNCTION had_credits(), end_free_credits() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION had_credits(), end_free_credits() TO poshora_app;
        SQL);
        ChangeFunction::text('move_credits()', self::LINE, self::START_ONCE);
    }

    public function down(): void
    {
        if (DB::table('credit_moves')->where('kind', 'ended')->exists()) {
            throw new RuntimeException('Free credits have ended that the older version would give back.');
        }

        ChangeFunction::text('move_credits()', self::START_ONCE, self::LINE);
        DB::unprepared("
            DROP FUNCTION had_credits(), end_free_credits();
            DELETE FROM start_given WHERE what = 'credits';
            ALTER TABLE credit_moves DROP CONSTRAINT credits_kind;
            ALTER TABLE credit_moves ADD CONSTRAINT credits_kind CHECK (CASE kind
                WHEN 'start' THEN amount BETWEEN 0 AND 10000 AND turn_id IS NULL
                WHEN 'held' THEN amount BETWEEN -1000 AND -1 AND turn_id IS NOT NULL
                WHEN 'back' THEN amount BETWEEN 1 AND 1000 AND turn_id IS NOT NULL
                ELSE false END);
        ");
    }
};
