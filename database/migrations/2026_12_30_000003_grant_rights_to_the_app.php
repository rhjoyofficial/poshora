<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The website signs in as poshora_app. Each table is granted by name, so a new
 * table is closed until somebody decides what the website may do with it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            GRANT SELECT, INSERT, UPDATE ON users, shops TO poshora_app;
            GRANT SELECT, INSERT, UPDATE, DELETE ON sign_in_codes, sessions TO poshora_app;
            GRANT SELECT, INSERT, UPDATE, DELETE ON shop_members, member_permissions TO poshora_app;
            GRANT SELECT, INSERT ON audit_entries TO poshora_app;
            GRANT SELECT, INSERT, UPDATE, DELETE ON jobs, job_batches, failed_jobs, cache, cache_locks TO poshora_app;
            GRANT USAGE ON ALL SEQUENCES IN SCHEMA public TO poshora_app;
            GRANT EXECUTE ON FUNCTION my_invites(), answer_invite(bigint, boolean) TO poshora_app;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            REVOKE ALL ON ALL TABLES IN SCHEMA public FROM poshora_app;
            REVOKE ALL ON ALL SEQUENCES IN SCHEMA public FROM poshora_app;
            REVOKE ALL ON FUNCTION my_invites(), answer_invite(bigint, boolean) FROM poshora_app;
        SQL);
    }
};
