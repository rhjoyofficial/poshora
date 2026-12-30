<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // The marks of the sentences the seller has papers for. Another sentence is asked about again.
        DB::unprepared("ALTER TABLE products ADD COLUMN papers jsonb NOT NULL DEFAULT '[]'
            CHECK (jsonb_typeof(papers) = 'array' AND jsonb_array_length(papers) <= 200);");
    }

    public function down(): void
    {
        if (DB::table('products')->whereRaw("papers <> '[]'")->exists()) {
            throw new RuntimeException('Sellers have said that they have papers. Go back with the code only and leave the column.');
        }
        DB::unprepared('ALTER TABLE products DROP COLUMN papers;');
    }
};
