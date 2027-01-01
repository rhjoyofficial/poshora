<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** A background for an ad is drawn and paid for like a logo. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared("
            ALTER TABLE design_turns DROP CONSTRAINT turns_way, ADD CONSTRAINT turns_way CHECK (way IN ('chat','hand','back','logo','ground') AND (way IN ('chat','logo','ground')) = (said IS NOT NULL));
            ALTER TABLE design_turns DROP CONSTRAINT turns_logo_has_no_draft, ADD CONSTRAINT turns_logo_has_no_draft CHECK (way NOT IN ('logo','ground') OR draft IS NULL);
        ");
    }

    public function down(): void
    {
        if (DB::table('design_turns')->where('way', 'ground')->exists()) {
            throw new RuntimeException('Shops have had backgrounds drawn. Go back with the code only: the older code does not mind them.');
        }

        DB::unprepared("
            ALTER TABLE design_turns DROP CONSTRAINT turns_way, ADD CONSTRAINT turns_way CHECK (way IN ('chat','hand','back','logo') AND (way IN ('chat','logo')) = (said IS NOT NULL));
            ALTER TABLE design_turns DROP CONSTRAINT turns_logo_has_no_draft, ADD CONSTRAINT turns_logo_has_no_draft CHECK (way <> 'logo' OR draft IS NULL);
        ");
    }
};
