<?php

use App\Support\ChangeFunction;
use App\Support\OlderVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One person may have several shops. The free orders are for the person: all shops of one owner
 * that have no paid plan share them. A shop with a paid plan counts alone, as before.
 */
return new class extends Migration
{
    private const TOGETHER = '= ANY ((SELECT g.shops FROM g)::bigint[])';

    private const IN_THE_MONTH = "(o.created_at >= m.start OR o.counts_from >= m.start) AND o.state <> 'cancelled' AND o.binned_at IS NULL";

    private const ALL_OF_THE_OWNER = "JOIN public.shop_members a ON a.shop_id = %s.shop_id AND a.role = 'owner' JOIN public.shop_members b ON b.user_id = a.user_id AND b.role = 'owner'";

    /** @return array<string, list<array{string, string}>> what stands in each function, and what comes in its place */
    private function changes(): array
    {
        return [
            'plan_use(timestamptz)' => [
                // The row rules would hide the other shops of the owner. So every table in it is narrowed by hand.
                [" STABLE\n SET search_path", " STABLE SECURITY DEFINER\n SET search_path"],
                ['p AS (SELECT * FROM public.plans l', 'g AS (SELECT array(SELECT public.plan_pool(at)) AS shops), '.self::orders().', p AS (SELECT * FROM public.plans l'],
                ['(SELECT count(*) FROM public.orders o, m WHERE o.shop_id = public.current_shop() AND '.self::IN_THE_MONTH.')', '(SELECT count(*) FROM these)'],
                ['public.plan_warnings w WHERE w.shop_id = public.current_shop()', 'public.plan_warnings w WHERE w.shop_id '.self::TOGETHER],
                ['public.plan_warnings u WHERE u.shop_id = w.shop_id', 'public.plan_warnings u WHERE u.shop_id '.self::TOGETHER],
                // A shop whose paid time is over brings its orders along. Nobody is stopped by that on the same day: the week begins then.
                ["(SELECT CASE WHEN s.runs THEN s.since ELSE (s.until_day + 1)::timestamp AT TIME ZONE 'Asia/Dhaka' END FROM s)",
                    "(SELECT max(CASE WHEN x.until_day >= (at AT TIME ZONE 'Asia/Dhaka')::date THEN x.since ELSE (x.until_day + 1)::timestamp AT TIME ZONE 'Asia/Dhaka' END) FROM public.shop_plans x WHERE x.shop_id ".self::TOGETHER.')'],
                ['AS began FROM public.orders o, m', 'AS began FROM these o'],
                ['WHERE p.orders IS NOT NULL AND o.shop_id = public.current_shop() AND '.self::IN_THE_MONTH, 'WHERE p.orders IS NOT NULL'],
            ],
            'note_crossing()' => [
                ["'crossing ' || NEW.shop_id", "'crossing ' || (SELECT min(x) FROM public.plan_pool(clock_timestamp()) x)"],
                ['INSERT INTO public.plan_warnings (shop_id, kind, about, created_at)', 'PERFORM public.plan_tell('],
                ["SELECT NEW.shop_id, 'crossed', month || CASE WHEN EXISTS (SELECT FROM public.plan_warnings w WHERE w.shop_id = NEW.shop_id AND w.kind = 'under' AND w.about = month) THEN",
                    "'crossed', month || CASE WHEN public.plan_told('under', month, clock_timestamp()) THEN"],
                ['ON CONFLICT DO NOTHING;', ') /* once for all that count together */;'],
            ],
            'shops_to_warn()' => [
                ['SELECT o.shop_id FROM public.orders o', 'SELECT b.shop_id FROM public.orders o '.sprintf(self::ALL_OF_THE_OWNER, 'o')],
                ['GROUP BY o.shop_id HAVING', 'GROUP BY b.shop_id HAVING'],
                ['SELECT w.shop_id FROM public.plan_warnings w', 'SELECT b.shop_id FROM public.plan_warnings w '.sprintf(self::ALL_OF_THE_OWNER, 'w')],
            ],
        ];
    }

    /** In two parts, because with "or" between them the database reads every order that the shops ever had. */
    private static function orders(): string
    {
        $part = 'SELECT o.id, o.created_at, o.counts_from FROM m, public.orders o WHERE o.shop_id '.self::TOGETHER." AND o.state <> 'cancelled' AND o.binned_at IS NULL AND ";

        return "these AS MATERIALIZED ({$part}o.created_at >= m.start UNION ALL {$part}o.counts_from >= m.start AND o.created_at < m.start)";
    }

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- The shops that share one number of orders with the open one, itself among them.
            CREATE OR REPLACE FUNCTION plan_pool(at timestamptz) RETURNS SETOF bigint
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT public.current_shop() WHERE public.current_shop() IS NOT NULL
                      UNION
                      SELECT b.shop_id FROM public.shop_members a JOIN public.shop_members b ON b.user_id = a.user_id AND b.role = 'owner'
                       WHERE a.shop_id = public.current_shop() AND a.role = 'owner'
                         AND NOT EXISTS (SELECT FROM public.shop_plans x WHERE x.shop_id IN (a.shop_id, b.shop_id) AND x.until_day >= (at AT TIME ZONE 'Asia/Dhaka')::date) $$;

            -- Whether the owner was told this already, in whatever shop.
            CREATE OR REPLACE FUNCTION plan_told(what text, about_what text, at timestamptz) RETURNS boolean
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT EXISTS (SELECT FROM public.plan_warnings w WHERE w.shop_id IN (SELECT public.plan_pool(at)) AND w.kind = what AND w.about = about_what) $$;

            -- Writes down that the owner is told now. True if it is the first time.
            CREATE OR REPLACE FUNCTION plan_tell(what text, about_what text, at timestamptz) RETURNS boolean
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    -- Two shops of one owner can be looked at in the same moment.
                    PERFORM pg_advisory_xact_lock(hashtextextended('crossing ' || (SELECT min(x) FROM public.plan_pool(at) x), 0));
                    IF public.plan_told(what, about_what, at) THEN
                        RETURN false;
                    END IF;
                    INSERT INTO public.plan_warnings (shop_id, kind, about, created_at) VALUES (public.current_shop(), what, about_what, at);
                    RETURN true;
                END $$;

            -- The seats of the person who is signed in, also while one shop is open.
            CREATE OR REPLACE FUNCTION my_shops() RETURNS TABLE (name varchar, slug varchar, status varchar, role varchar)
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT s.name, s.slug, s.status, m.role FROM public.shop_members m JOIN public.shops s ON s.id = m.shop_id
                       WHERE m.user_id = public.current_person() AND m.status = 'active' ORDER BY s.name, s.id $$;

            REVOKE ALL ON FUNCTION plan_pool(timestamptz), plan_tell(text, text, timestamptz), plan_told(text, text, timestamptz), my_shops() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION plan_pool(timestamptz), plan_tell(text, text, timestamptz), plan_told(text, text, timestamptz), my_shops() TO poshora_app;
        SQL);
        foreach ($this->changes() as $function => $changes) {
            ChangeFunction::texts($function, $changes);
        }
    }

    public function down(): void
    {
        OlderVersion::refuseIfSites();
        foreach ($this->changes() as $function => $changes) {
            ChangeFunction::texts($function, array_map(fn (array $change) => [$change[1], $change[0]], array_reverse($changes)));
        }
        DB::unprepared('DROP FUNCTION my_shops(), plan_tell(text, text, timestamptz), plan_told(text, text, timestamptz), plan_pool(timestamptz)');
    }
};
