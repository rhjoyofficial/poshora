<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shops', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80);
            $table->string('slug', 40)->unique();
            $table->string('status', 12)->default('draft');
            $table->timestampsTz();
        });

        DB::statement("ALTER TABLE shops ADD CONSTRAINT shops_slug_shape CHECK (slug ~ '^[a-z0-9]([a-z0-9-]{1,38})[a-z0-9]$')");
        DB::statement("ALTER TABLE shops ADD CONSTRAINT shops_status_known CHECK (status IN ('draft','live','paused','closed'))");

        Schema::create('shop_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained();
            $table->string('phone', 14);
            $table->string('name', 80)->nullable();
            $table->string('role', 12);
            $table->string('status', 10)->default('invited');
            $table->timestampTz('joined_at')->nullable();
            $table->smallInteger('times_declined')->default(0);
            $table->timestampTz('declined_at')->nullable();
            $table->timestampsTz();
            $table->unique(['shop_id', 'phone']);
            $table->unique(['shop_id', 'user_id']);
            // Lets the permission table point at (shop, member) together, so a
            // permission can never belong to one shop and a member of another.
            $table->unique(['shop_id', 'id']);
            $table->index('user_id');
        });

        DB::statement("ALTER TABLE shop_members ADD CONSTRAINT members_role_known CHECK (role IN ('owner','manager','order_staff','packer','accounts'))");
        DB::statement("ALTER TABLE shop_members ADD CONSTRAINT members_status_known CHECK (status IN ('invited','active','removed'))");
        DB::statement("ALTER TABLE shop_members ADD CONSTRAINT members_active_has_user CHECK (status <> 'active' OR user_id IS NOT NULL)");
        DB::statement("CREATE UNIQUE INDEX members_one_owner ON shop_members (shop_id) WHERE role = 'owner'");

        Schema::create('member_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('member_id');
            $table->string('permission', 40);
            $table->boolean('allowed');
            $table->timestampsTz();
            $table->foreign(['shop_id', 'member_id'])->references(['shop_id', 'id'])->on('shop_members')->cascadeOnDelete();
            $table->unique(['member_id', 'permission']);
        });

        Schema::create('audit_entries', function (Blueprint $table) {
            $table->id();
            // No cascade: the record of what happened outlives everything else.
            $table->foreignId('shop_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            // The name at that moment. Later changes must not rewrite history.
            $table->string('by_name', 80)->nullable();
            $table->string('action', 60);
            $table->string('subject_type', 40)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->jsonb('before')->nullable();
            $table->jsonb('after')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['shop_id', 'created_at']);
        });

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION current_shop() RETURNS bigint LANGUAGE sql STABLE
                AS $$ SELECT nullif(current_setting('app.shop_id', true), '')::bigint $$;
            CREATE OR REPLACE FUNCTION current_person() RETURNS bigint LANGUAGE sql STABLE
                AS $$ SELECT nullif(current_setting('app.user_id', true), '')::bigint $$;

            ALTER TABLE shops ENABLE ROW LEVEL SECURITY;
            CREATE POLICY shops_read   ON shops FOR SELECT USING (true);
            CREATE POLICY shops_open   ON shops FOR INSERT WITH CHECK (true);
            CREATE POLICY shops_change ON shops FOR UPDATE USING (id = current_shop()) WITH CHECK (id = current_shop());

            ALTER TABLE shop_members ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON shop_members USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            -- A person may see their own seats before a shop is chosen.
            CREATE POLICY own_seats ON shop_members FOR SELECT
                USING (current_shop() IS NULL AND user_id = current_person());

            ALTER TABLE member_permissions ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON member_permissions USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());

            ALTER TABLE audit_entries ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop_read ON audit_entries FOR SELECT USING (shop_id = current_shop());
            CREATE POLICY own_shop_add  ON audit_entries FOR INSERT WITH CHECK (shop_id IS NULL OR shop_id = current_shop());

            -- The database itself stamps who and when, so the website cannot
            -- write a line in another person's name or with an old date.
            CREATE OR REPLACE FUNCTION stamp_audit_entry() RETURNS trigger LANGUAGE plpgsql
                AS $$ BEGIN
                    NEW.user_id := public.current_person();
                    NEW.created_at := now();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER stamp BEFORE INSERT ON audit_entries FOR EACH ROW EXECUTE FUNCTION stamp_audit_entry();

            -- The two functions below run as the table owner because no shop is
            -- chosen yet. They only ever touch the caller's own proved phone.
            CREATE OR REPLACE FUNCTION my_invites() RETURNS TABLE (id bigint, shop varchar, role varchar)
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$
                    SELECT m.id, s.name, m.role
                      FROM public.shop_members m
                      JOIN public.users u ON u.phone = m.phone
                      JOIN public.shops s ON s.id = m.shop_id
                     WHERE u.id = public.current_person() AND m.status = 'invited'
                     -- Oldest first: a pile of new ones cannot hide an old one.
                     ORDER BY m.updated_at, m.id LIMIT 20
                $$;

            -- Gives back the address of the shop, or nothing if there was no such invite.
            CREATE OR REPLACE FUNCTION answer_invite(seat bigint, yes boolean) RETURNS varchar
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$
                DECLARE done record;
                BEGIN
                    -- A second tap on the same button is not an error.
                    IF yes THEN
                        SELECT s.slug INTO done FROM public.shop_members m JOIN public.shops s ON s.id = m.shop_id
                         WHERE m.id = seat AND m.status = 'active' AND m.user_id = public.current_person();
                        IF FOUND THEN RETURN done.slug; END IF;
                    END IF;

                    UPDATE public.shop_members m
                       SET user_id = CASE WHEN yes THEN u.id END,
                           status = CASE WHEN yes THEN 'active' ELSE 'removed' END,
                           joined_at = CASE WHEN yes THEN now() END,
                           times_declined = CASE WHEN yes THEN 0 ELSE m.times_declined + 1 END,
                           declined_at = CASE WHEN yes THEN NULL ELSE now() END,
                           updated_at = now(),
                           name = coalesce(m.name, u.name)
                      FROM public.users u
                     WHERE m.id = seat AND m.status = 'invited'
                       AND u.id = public.current_person() AND m.phone = u.phone
                    RETURNING m.shop_id, m.name INTO done;
                    IF NOT FOUND THEN
                        -- Two taps at once: the other one has just finished.
                        RETURN (SELECT s.slug FROM public.shop_members m JOIN public.shops s ON s.id = m.shop_id
                                 WHERE yes AND m.id = seat AND m.status = 'active' AND m.user_id = public.current_person());
                    END IF;

                    INSERT INTO public.audit_entries (shop_id, action, subject_type, subject_id, by_name, after)
                    VALUES (done.shop_id, CASE WHEN yes THEN 'staff.joined' ELSE 'staff.declined' END,
                            'shop_members', seat, done.name, jsonb_build_object('name', done.name));

                    RETURN (SELECT slug FROM public.shops WHERE id = done.shop_id);
                END $$;
            REVOKE ALL ON FUNCTION my_invites(), answer_invite(bigint, boolean) FROM PUBLIC;
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS my_invites(), answer_invite(bigint, boolean)');
        Schema::dropIfExists('audit_entries');
        DB::statement('DROP FUNCTION IF EXISTS stamp_audit_entry()');
        Schema::dropIfExists('member_permissions');
        Schema::dropIfExists('shop_members');
        Schema::dropIfExists('shops');
        DB::statement('DROP FUNCTION IF EXISTS current_shop()');
        DB::statement('DROP FUNCTION IF EXISTS current_person()');
    }
};
