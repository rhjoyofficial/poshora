<?php

use App\Support\ChangeFunction;
use App\Support\OlderVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const FRONTS = 'UNION ALL SELECT f.shop_id, f.picture FROM public.shop_fronts f';

    private const AND_PICTURES = self::FRONTS."\n                        UNION ALL SELECT k.shop_id, k.path FROM public.shop_pictures k";

    public function up(): void
    {
        Schema::table('shop_fronts', function (Blueprint $table) {
            $table->string('motto', 80)->nullable();
            $table->string('logo', 32)->nullable();
            $table->smallInteger('logo_width')->nullable();
            $table->smallInteger('logo_height')->nullable();
            // The name is in the logo already, so it is not written beside it.
            $table->boolean('logo_alone')->default(false);
            $table->jsonb('links')->default('{}');
            $table->string('map', 1000)->nullable();
        });

        // Every picture that was put in for the looks of the shop, used or not. Photos of products have their own table.
        Schema::create('shop_pictures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('path', 32);
            $table->smallInteger('width');
            $table->smallInteger('height');
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['shop_id', 'path']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE shop_fronts ADD CONSTRAINT fronts_logo CHECK (num_nonnulls(logo, logo_width, logo_height) IN (0, 3) AND logo ~ '^[a-z0-9]{32}$' AND logo_width BETWEEN 1 AND 1200 AND logo_height BETWEEN 1 AND 1200);
            ALTER TABLE shop_fronts ADD CONSTRAINT fronts_links CHECK (jsonb_typeof(links) = 'object' AND length(links::text) <= 2000);
            ALTER TABLE shop_pictures ADD CONSTRAINT pictures_shape CHECK (path ~ '^[a-z0-9]{32}$' AND width BETWEEN 1 AND 1200 AND height BETWEEN 1 AND 1200);

            -- What is in use today, and what an older look still needs.
            INSERT INTO shop_pictures (shop_id, path, width, height)
                SELECT shop_id, photo ->> 'path', max((photo ->> 'width')::int), max((photo ->> 'height')::int) FROM (
                    SELECT shop_id, jsonb_build_object('path', picture, 'width', picture_width, 'height', picture_height) AS photo FROM shop_fronts WHERE picture IS NOT NULL
                    UNION ALL SELECT shop_id, jsonb_path_query(sections, '$[*].photo') FROM shop_fronts
                    UNION ALL SELECT shop_id, jsonb_path_query(design, '$.photo') FROM design_versions
                    UNION ALL SELECT shop_id, jsonb_path_query(design, '$.sections[*].photo') FROM design_versions
                    UNION ALL SELECT shop_id, jsonb_path_query(draft, '$.photo') FROM design_turns WHERE closed_at IS NULL
                    UNION ALL SELECT shop_id, jsonb_path_query(draft, '$.sections[*].photo') FROM design_turns WHERE closed_at IS NULL
                ) every WHERE jsonb_typeof(photo) = 'object' AND photo ->> 'path' ~ '^[a-z0-9]{32}$' GROUP BY 1, 2;

            ALTER TABLE shop_pictures ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON shop_pictures USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            GRANT SELECT, INSERT, DELETE ON shop_pictures TO poshora_app;
            -- To hold a row while it is being chosen, so that nobody deletes it in the same moment.
            GRANT UPDATE (created_at) ON shop_pictures TO poshora_app;
            GRANT USAGE ON SEQUENCE shop_pictures_id_seq TO poshora_app;
            SQL);

        ChangeFunction::text('forget_shop(bigint)', self::FRONTS, self::AND_PICTURES);
    }

    public function down(): void
    {
        OlderVersion::refuseIfSites();
        ChangeFunction::text('forget_shop(bigint)', self::AND_PICTURES, self::FRONTS);
        Schema::drop('shop_pictures');
        DB::unprepared('ALTER TABLE shop_fronts DROP CONSTRAINT fronts_logo, DROP CONSTRAINT fronts_links');
        Schema::table('shop_fronts', fn (Blueprint $table) => $table->dropColumn(['motto', 'logo', 'logo_width', 'logo_height', 'logo_alone', 'links', 'map']));
    }
};
