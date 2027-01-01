<?php

use App\Support\OlderVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** A logo that is drawn is a wish like one in the chat, so its credits are held and given back in the same way. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared("
            ALTER TABLE design_turns DROP CONSTRAINT turns_way, ADD CONSTRAINT turns_way CHECK (way IN ('chat','hand','back','logo') AND (way IN ('chat','logo')) = (said IS NOT NULL));
            ALTER TABLE design_turns ADD CONSTRAINT turns_logo_has_no_draft CHECK (way <> 'logo' OR draft IS NULL);
            ALTER TABLE writings DROP CONSTRAINT writings_kind_check, ADD CONSTRAINT writings_kind_check CHECK (kind IN ('product', 'shop', 'design', 'logo'));
        ");
    }

    public function down(): void
    {
        OlderVersion::refuseIfSites();
        if (DB::table('design_turns')->where('way', 'logo')->exists()) {
            throw new RuntimeException('Shops have had logos drawn. Go back with the code only: the older code does not mind them.');
        }

        DB::unprepared("
            ALTER TABLE design_turns DROP CONSTRAINT turns_logo_has_no_draft, DROP CONSTRAINT turns_way, ADD CONSTRAINT turns_way CHECK (way IN ('chat','hand','back') AND (way = 'chat') = (said IS NOT NULL));
            ALTER TABLE writings DROP CONSTRAINT writings_kind_check, ADD CONSTRAINT writings_kind_check CHECK (kind IN ('product', 'shop', 'design'));
        ");
    }
};
