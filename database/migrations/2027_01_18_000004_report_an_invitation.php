<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_members', fn (Blueprint $table) => $table->timestampTz('reported_at')->nullable());

        DB::unprepared("
            CREATE INDEX members_reported ON shop_members (shop_id) WHERE reported_at IS NOT NULL;

            -- No to a shop that this person does not know. The shop sees an ordinary no, and may not ask again.
            CREATE OR REPLACE FUNCTION report_invite(seat bigint) RETURNS boolean
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS \$\$ DECLARE done record; BEGIN
                    UPDATE public.shop_members m
                       SET status = 'removed', user_id = NULL, joined_at = NULL, times_declined = greatest(m.times_declined + 1, 2), declined_at = now(), reported_at = now(), updated_at = now(), name = coalesce(m.name, u.name)
                      FROM public.users u WHERE m.id = seat AND m.status = 'invited' AND u.id = public.current_person() AND m.phone = u.phone
                    RETURNING m.shop_id, m.name INTO done;
                    IF NOT FOUND THEN RETURN false; END IF;
                    INSERT INTO public.audit_entries (shop_id, action, subject_type, subject_id, by_name, after)
                    VALUES (done.shop_id, 'staff.declined', 'shop_members', seat, done.name, jsonb_build_object('name', done.name));
                    RETURN true;
                END \$\$;

            -- Shops that three people reported within 90 days.
            CREATE OR REPLACE FUNCTION reported_shops() RETURNS TABLE (shop_id bigint, people bigint)
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS \$\$ SELECT m.shop_id, count(*) FROM public.shop_members m WHERE m.reported_at > now() - interval '90 days' GROUP BY m.shop_id HAVING count(*) >= 3 \$\$;

            REVOKE ALL ON FUNCTION report_invite(bigint), reported_shops() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION report_invite(bigint), reported_shops() TO poshora_app;
        ");
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION report_invite(bigint); DROP FUNCTION reported_shops();');
        Schema::table('shop_members', fn (Blueprint $table) => $table->dropColumn('reported_at'));
    }
};
