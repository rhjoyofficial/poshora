<?php

namespace Tests\Feature;

use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use LogicException;
use Tests\TestCase;

final class ShopSeparationTest extends TestCase
{
    public function test_the_website_role_cannot_switch_the_rules_off(): void
    {
        $role = DB::selectOne('select current_user as name, rolsuper, rolbypassrls from pg_roles where rolname = current_user');

        $this->assertSame('poshora_app', $role->name);
        $this->assertFalse($role->rolsuper);
        $this->assertFalse($role->rolbypassrls);
        $this->assertSame(0, DB::table('pg_tables')->where('tableowner', 'poshora_app')->count());
    }

    /** A new shop table without rules fails here, before anybody can use it. */
    public function test_every_table_with_a_shop_has_row_rules(): void
    {
        $tables = DB::select(<<<'SQL'
            select c.relname as name, c.relrowsecurity as rules
            from pg_class c
            join pg_namespace n on n.oid = c.relnamespace and n.nspname = 'public'
            join pg_attribute a on a.attrelid = c.oid and a.attname = 'shop_id' and not a.attisdropped
            where c.relkind in ('r', 'p')
        SQL);

        $this->assertGreaterThanOrEqual(3, count($tables));
        foreach ($tables as $table) {
            $this->assertTrue($table->rules, "$table->name has no row rules");
        }
    }

    public function test_raw_sql_sees_only_the_chosen_shop_in_every_table(): void
    {
        $mine = $this->shop($this->person());
        $other = $this->shop($this->person('+8801712000002', 'Karim'), 'karim-store');
        $tenant = app(Tenant::class);

        $tenant->run($other, fn () => Member::query()->firstOrFail()->adjustments()->create(['permission' => 'orders', 'allowed' => false]));

        foreach (['shop_members', 'audit_entries', 'member_permissions'] as $table) {
            $tenant->enter($other);
            $this->assertGreaterThan(0, DB::table($table)->count(), "$table should have a row to protect");

            $tenant->enter($mine);
            $this->assertSame(0, DB::table($table)->where('shop_id', $other->id)->count(), $table);

            $tenant->enter(null);
            $this->assertSame(0, DB::table($table)->count(), "$table must be empty when no shop is chosen");
        }
    }

    public function test_raw_sql_cannot_write_into_another_shop(): void
    {
        $mine = $this->shop($this->person());
        $other = $this->shop($this->person('+8801712000002'), 'karim-store');
        app(Tenant::class)->enter($mine);

        $this->assertSame(0, DB::table('shop_members')->where('shop_id', $other->id)->update(['role' => 'packer']));
        $this->assertSame(0, DB::table('shops')->where('id', $other->id)->update(['name' => 'Taken']));

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('row-level security');
        DB::table('shop_members')->insert(['shop_id' => $other->id, 'phone' => '+8801712000009', 'role' => 'manager', 'status' => 'invited']);
    }

    public function test_a_model_refuses_to_work_without_a_shop(): void
    {
        $this->expectException(LogicException::class);
        Member::query()->count();
    }

    public function test_the_shop_is_put_back_after_a_failure(): void
    {
        $mine = $this->shop($this->person());
        $other = $this->shop($this->person('+8801712000002'), 'karim-store');
        $tenant = app(Tenant::class);
        $tenant->enter($mine);

        try {
            $tenant->run($other, fn () => DB::transaction(fn () => DB::statement('select 1/0')));
            $this->fail('The broken statement should have failed.');
        } catch (QueryException) {
        }

        $this->assertSame($mine->id, $tenant->shopId());
        $this->assertSame($mine->id, DB::scalar('select current_shop()'));
    }

    public function test_a_queue_job_starts_without_the_last_jobs_shop(): void
    {
        app(Tenant::class)->enter($this->shop($this->person()));

        Queue::push(function (): void {
            cache()->put('shop_in_job', DB::scalar('select current_shop()') ?? 'none');
        });

        $this->assertSame('none', cache('shop_in_job'));
    }

    public function test_the_change_log_cannot_be_edited(): void
    {
        app(Tenant::class)->enter($this->shop($this->person()));

        foreach (['update audit_entries set action = \'x\'', 'delete from audit_entries', 'truncate audit_entries'] as $sql) {
            try {
                DB::transaction(fn () => DB::statement($sql));
                $this->fail("$sql should have been refused.");
            } catch (QueryException $e) {
                $this->assertStringContainsString('permission denied', $e->getMessage());
            }
        }
    }

    public function test_a_stranger_gets_not_found_for_a_shop_that_exists(): void
    {
        $this->shop($this->person());
        $stranger = $this->person('+8801712000002');

        $this->actingAs($stranger)->get('/s/rongdhonu')->assertNotFound();
        $this->actingAs($stranger)->get('/s/rongdhonu/staff')->assertNotFound();
        $this->actingAs($stranger)->get('/s/no-such-shop')->assertNotFound();
    }

    public function test_a_member_of_another_shop_cannot_be_changed(): void
    {
        $owner = $this->person();
        $this->shop($owner);
        $other = $this->shop($this->person('+8801712000002'), 'karim-store');
        $victim = $this->seat($other, $this->person('+8801712000003'), Role::Packer);

        $this->actingAs($owner)->patch("/s/rongdhonu/staff/$victim->id", ['role' => 'manager', 'on' => []])->assertNotFound();
        $this->actingAs($owner)->delete("/s/rongdhonu/staff/$victim->id")->assertNotFound();

        $this->assertSame(Role::Packer, app(Tenant::class)->run($other, fn () => $victim->refresh()->role));
    }
}
