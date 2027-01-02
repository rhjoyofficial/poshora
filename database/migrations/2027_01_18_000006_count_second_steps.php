<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Wrong codes at the second step. In memory a count can be thrown away when it is full, and then the guessing begins anew. */
    public function up(): void
    {
        DB::unprepared('
            CREATE TABLE second_tries (
                user_id bigint NOT NULL REFERENCES users (id) ON DELETE CASCADE,
                way varchar(20) NOT NULL,
                span varchar(10) NOT NULL,
                tries integer NOT NULL,
                ends_at timestamptz NOT NULL,
                PRIMARY KEY (user_id, way, span)
            );
            ALTER TABLE second_tries ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_tries ON second_tries USING (user_id = current_person()) WITH CHECK (user_id = current_person());
            GRANT SELECT, INSERT, DELETE ON second_tries TO poshora_app;
            GRANT UPDATE (tries, ends_at) ON second_tries TO poshora_app;
        ');
    }

    public function down(): void
    {
        DB::unprepared('DROP TABLE second_tries');
    }
};
