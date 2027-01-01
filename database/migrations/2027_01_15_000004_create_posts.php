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
        // News of a site: a list, and a page for each.
        Schema::create('posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('title', 120);
            $table->text('text');
            $table->string('photo', 32)->nullable();
            $table->smallInteger('photo_width')->nullable();
            $table->smallInteger('photo_height')->nullable();
            // The day that stands on it. One that lies ahead is shown from that day on.
            $table->date('for_day');
            $table->boolean('live')->default(false);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('updated_at')->useCurrent();
            $table->index(['shop_id', 'for_day', 'id']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE posts ADD CONSTRAINT posts_text CHECK (length(text) <= 20000);
            ALTER TABLE posts ADD CONSTRAINT posts_photo CHECK ((photo IS NULL) = (photo_width IS NULL) AND (photo IS NULL) = (photo_height IS NULL));
            ALTER TABLE posts ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON posts USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            GRANT SELECT, INSERT, UPDATE, DELETE ON posts TO poshora_app;
            GRANT USAGE ON SEQUENCE posts_id_seq TO poshora_app;
            SQL);
    }

    public function down(): void
    {
        OlderVersion::refuseIfSites();
        Schema::drop('posts');
    }
};
