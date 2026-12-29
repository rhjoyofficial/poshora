<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name', 80)->nullable();
            $table->string('phone', 14)->unique();
            $table->string('email')->nullable();
            $table->string('google_id')->nullable()->unique();
            $table->string('locale', 2)->default('bn');
            $table->rememberToken();
            $table->timestampsTz();
        });

        DB::statement("ALTER TABLE users ADD CONSTRAINT users_phone_shape CHECK (phone ~ '^\\+8801[3-9][0-9]{8}$')");

        Schema::create('sign_in_codes', function (Blueprint $table) {
            $table->id();
            $table->string('phone', 14);
            $table->string('kind', 8);
            $table->string('code_hash', 64);
            $table->smallInteger('tries')->default(0);
            $table->timestampTz('ends_at');
            $table->timestampTz('used_at')->nullable();
            $table->timestampTz('created_at');
            $table->index(['phone', 'id']);
        });

        DB::statement("ALTER TABLE sign_in_codes ADD CONSTRAINT codes_kind_known CHECK (kind IN ('browser','known','long'))");

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('sign_in_codes');
        Schema::dropIfExists('users');
    }
};
