<?php

use App\Support\OlderVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            CREATE TABLE writings (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
                shop_id bigint NOT NULL REFERENCES shops ON DELETE CASCADE,
                user_id bigint NOT NULL REFERENCES users,
                kind varchar(10) NOT NULL CHECK (kind IN ('product', 'shop')),
                state varchar(10) NOT NULL DEFAULT 'asked' CHECK (state IN ('asked', 'done', 'failed')),
                read integer NOT NULL DEFAULT 0 CHECK (read >= 0),
                wrote integer NOT NULL DEFAULT 0 CHECK (wrote >= 0),
                created_at timestamptz NOT NULL DEFAULT now()
            );
            CREATE INDEX writings_of_the_day ON writings (shop_id, created_at);
            ALTER TABLE writings ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON writings USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            GRANT SELECT, INSERT ON writings TO poshora_app;
            GRANT UPDATE (state, read, wrote) ON writings TO poshora_app;
        SQL);
    }

    public function down(): void
    {
        OlderVersion::refuseIfImported();

        DB::unprepared('DROP TABLE writings;');
    }
};
