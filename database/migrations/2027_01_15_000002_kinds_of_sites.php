<?php

use App\Support\OlderVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_fronts', function (Blueprint $table) {
            $table->string('site', 12)->default('shop');
            // Off: no basket, no checkout and no goods for buyers. Nothing is deleted.
            $table->boolean('sells')->default(true);
        });
        DB::unprepared("ALTER TABLE shop_fronts ADD CONSTRAINT fronts_site CHECK (site IN ('shop', 'single', 'restaurant', 'school', 'doctor', 'travel', 'news', 'company'))");
    }

    public function down(): void
    {
        OlderVersion::refuseIfSites();
        DB::unprepared('ALTER TABLE shop_fronts DROP CONSTRAINT fronts_site');
        Schema::table('shop_fronts', fn (Blueprint $table) => $table->dropColumn(['site', 'sells']));
    }
};
