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
            CREATE FUNCTION current_shop() RETURNS bigint LANGUAGE sql STABLE
                AS $$ SELECT nullif(current_setting('app.shop_id', true), '')::bigint $$;
            CREATE FUNCTION current_person() RETURNS bigint LANGUAGE sql STABLE
                AS $$ SELECT nullif(current_setting('app.user_id', true), '')::bigint $$;

            ALTER TABLE shops ENABLE ROW LEVEL SECURITY;
            CREATE POLICY shops_read   ON shops FOR SELECT USING (true);
            CREATE POLICY shops_open   ON shops FOR INSERT WITH CHECK (true);
            CREATE POLICY shops_change ON shops FOR UPDATE USING (id = current_shop()) WITH CHECK (id = current_shop());

            ALTER TABLE shop_members ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON shop_members USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            -- A person may see their own seats before a shop is chosen.
            CREATE POLICY own_seats ON shop_members FOR SELECT USING (user_id = current_person());

            ALTER TABLE member_permissions ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON member_permissions USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());

            ALTER TABLE audit_entries ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop_read ON audit_entries FOR SELECT USING (shop_id = current_shop());
            CREATE POLICY own_shop_add  ON audit_entries FOR INSERT WITH CHECK (shop_id IS NULL OR shop_id = current_shop());

            -- Joins a signed-in person to every shop that invited their phone.
            -- It runs as the table owner because no single shop is chosen yet,
            -- and it only ever touches the caller's own verified phone.
            CREATE FUNCTION accept_invites() RETURNS integer
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$
                DECLARE joined integer;
                BEGIN
                    UPDATE public.shop_members m
                       SET user_id = u.id, status = 'active', joined_at = now(), updated_at = now(),
                           name = coalesce(m.name, u.name)
                      FROM public.users u
                     WHERE u.id = public.current_person()
                       AND m.phone = u.phone
                       AND m.status = 'invited'
                       AND m.user_id IS NULL;
                    GET DIAGNOSTICS joined = ROW_COUNT;
                    RETURN joined;
                END $$;
            REVOKE ALL ON FUNCTION accept_invites() FROM PUBLIC;
        SQL);
    }

    public function down(): void
    {
        DB::statement('DROP FUNCTION IF EXISTS accept_invites()');
        Schema::dropIfExists('audit_entries');
        Schema::dropIfExists('member_permissions');
        Schema::dropIfExists('shop_members');
        Schema::dropIfExists('shops');
        DB::statement('DROP FUNCTION IF EXISTS current_shop()');
        DB::statement('DROP FUNCTION IF EXISTS current_person()');
    }
};
