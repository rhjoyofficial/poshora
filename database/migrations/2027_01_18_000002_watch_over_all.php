<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What is wrong just now with the whole system. Nothing of a shop stands here.
        Schema::create('watch_faults', function (Blueprint $table): void {
            $table->string('name', 40)->primary();
            $table->string('text', 200);
            $table->boolean('urgent');
            $table->timestampTz('began_at');
            $table->timestampTz('seen_at');
            $table->timestampTz('told_at')->nullable();
            $table->boolean('reached')->default(false);
        });

        DB::unprepared("
            GRANT SELECT, INSERT, UPDATE, DELETE ON watch_faults TO poshora_app;

            -- Only numbers, over all shops: the same rows that bills:look, names:look and calls:look show to a person.
            CREATE OR REPLACE FUNCTION waits_for_us() RETURNS TABLE (bills bigint, names bigint, calls bigint)
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS \$\$ SELECT
                    (SELECT count(*) FROM public.pay_tries t WHERE t.bill_id IS NOT NULL
                        AND ((t.state = 'unsure' AND t.next_ask_at IS NULL) OR (t.state = 'paid' AND t.placed_at IS NULL AND t.paid_at < now() - interval '10 minutes'))),
                    (SELECT count(*) FROM public.bought_names n WHERE (n.state = 'waiting' OR n.renew_bill_id IS NOT NULL) AND n.paid_at < now() - interval '1 day'),
                    (SELECT count(*) FROM public.calls c WHERE c.state = 'unsure' AND c.created_at > now() - interval '1 day') \$\$;
            REVOKE ALL ON FUNCTION waits_for_us() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION waits_for_us() TO poshora_app;
        ");
    }

    public function down(): void
    {
        DB::unprepared('DROP FUNCTION waits_for_us()');
        Schema::drop('watch_faults');
    }
};
