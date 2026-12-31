<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A second proof at sign-in: a code from an app, or one of ten codes kept on paper. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Every visit that began before this moment is over.
            $table->timestampTz('signed_out_at')->nullable();
        });

        Schema::create('user_keys', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->text('secret');
            // A code counts once: the next one must be from a later half minute.
            $table->bigInteger('last_step')->default(0);
            $table->timestampTz('confirmed_at')->nullable();
            $table->timestampTz('lost_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
        });

        Schema::create('recovery_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('user_keys', 'user_id')->cascadeOnDelete();
            $table->char('code_hash', 64);
            $table->timestampTz('used_at')->nullable();
            $table->unique(['user_id', 'code_hash']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE user_keys ADD CONSTRAINT keys_lost_when_on CHECK (lost_at IS NULL OR confirmed_at IS NOT NULL);
            ALTER TABLE user_keys ENABLE ROW LEVEL SECURITY;
            ALTER TABLE recovery_codes ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_key ON user_keys USING (user_id = current_person()) WITH CHECK (user_id = current_person());
            CREATE POLICY own_codes ON recovery_codes USING (user_id = current_person()) WITH CHECK (user_id = current_person());
            GRANT SELECT, INSERT, DELETE ON user_keys, recovery_codes TO poshora_app;
            GRANT UPDATE (last_step, confirmed_at, lost_at) ON user_keys TO poshora_app;
            GRANT UPDATE (used_at) ON recovery_codes TO poshora_app;
            GRANT USAGE ON SEQUENCE recovery_codes_id_seq TO poshora_app;
        SQL);
    }

    public function down(): void
    {
        // Taking it back would open every account that asks for two proofs with one.
        if (DB::table('user_keys')->whereNotNull('confirmed_at')->exists()) {
            throw new RuntimeException('There are people with a second step that the older version cannot ask for.');
        }

        Schema::dropIfExists('recovery_codes');
        Schema::dropIfExists('user_keys');
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('signed_out_at'));
    }
};
