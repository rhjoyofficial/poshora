<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sign_in_codes', fn (Blueprint $table) => $table->timestampTz('sent_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('sign_in_codes', fn (Blueprint $table) => $table->dropColumn('sent_at'));
    }
};
