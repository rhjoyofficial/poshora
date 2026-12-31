<?php

use App\Support\OlderVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** The code of small tools that shops had made. A design only names one by its sign. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('design_tools', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->char('sign', 32);
            $table->text('html');
            $table->text('css');
            $table->text('script');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['shop_id', 'sign']);
        });

        // It is never changed: another code has another sign, so an older design shows the older tool.
        DB::unprepared("
            ALTER TABLE design_tools ADD CONSTRAINT tools_sign CHECK (sign ~ '^[0-9a-f]{32}$');
            ALTER TABLE design_tools ADD CONSTRAINT tools_size CHECK (octet_length(html) + octet_length(css) + octet_length(script) <= 50000);
            GRANT SELECT, INSERT ON design_tools TO poshora_app;
            GRANT USAGE ON SEQUENCE design_tools_id_seq TO poshora_app;
            ALTER TABLE design_tools ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON design_tools USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
        ");
    }

    public function down(): void
    {
        // Older code cannot read a design with a tool in it.
        OlderVersion::refuseIfUsed(['design_tools']);
        Schema::drop('design_tools');
    }
};
