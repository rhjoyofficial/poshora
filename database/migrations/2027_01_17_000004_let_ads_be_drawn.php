<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Lines for an ad are written like a product text: free, and counted in the same day. Ad pictures are kept as large as they were made. */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared("
            ALTER TABLE writings DROP CONSTRAINT writings_kind_check, ADD CONSTRAINT writings_kind_check CHECK (kind IN ('product', 'shop', 'design', 'logo', 'line'));
            ALTER TABLE shop_pictures DROP CONSTRAINT pictures_shape, ADD CONSTRAINT pictures_shape CHECK (path ~ '^[a-z0-9]{32}$' AND width BETWEEN 1 AND 1920 AND height BETWEEN 1 AND 1920);
        ");
    }

    public function down(): void
    {
        // Older code counts them as product texts, which is what they cost.
        DB::unprepared("
            UPDATE writings SET kind = 'product' WHERE kind = 'line';
            ALTER TABLE writings DROP CONSTRAINT writings_kind_check, ADD CONSTRAINT writings_kind_check CHECK (kind IN ('product', 'shop', 'design', 'logo'));
            ALTER TABLE shop_pictures DROP CONSTRAINT pictures_shape, ADD CONSTRAINT pictures_shape CHECK (path ~ '^[a-z0-9]{32}$' AND width BETWEEN 1 AND 1200 AND height BETWEEN 1 AND 1200) NOT VALID;
        ");
    }
};
