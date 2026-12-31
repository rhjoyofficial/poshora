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
        Schema::create('campaigns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('place', 10);
            // Their number for it. One that a person made up has none.
            $table->string('outside_id', 100)->nullable();
            $table->string('name', 120);
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['shop_id', 'id']);
        });
        Schema::table('orders', fn (Blueprint $table) => $table->unsignedBigInteger('campaign_id')->nullable());

        // What the ads of one campaign cost on one day.
        Schema::create('ad_days', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('shop_id');
            $table->unsignedBigInteger('campaign_id');
            $table->date('day');
            // In the money of the ad account, and what one of it cost the shop then. The rate of a day stays.
            $table->decimal('spend', 14, 2);
            $table->char('currency', 3);
            $table->decimal('rate', 10, 4);
            $table->bigInteger('amount');
            $table->string('how', 6);
            $table->string('by_name', 80)->nullable();
            $table->timestampTz('updated_at')->useCurrent();
            $table->foreign(['shop_id', 'campaign_id'])->references(['shop_id', 'id'])->on('campaigns')->cascadeOnDelete();
            $table->unique(['campaign_id', 'day']);
            $table->index(['shop_id', 'day']);
        });

        Schema::create('spend_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('place', 10);
            $table->string('code', 30);
            $table->text('secret');
            $table->string('key_end', 4);
            $table->decimal('rate', 10, 4);
            $table->string('state', 10)->default('new');
            $table->timestampTz('read_at')->nullable();
            $table->timestampTz('next_at')->useCurrent();
            $table->timestampsTz();
            $table->unique(['shop_id', 'place']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE campaigns ADD CONSTRAINT campaigns_place CHECK (place IN ('meta','tiktok','google','other') AND name <> '');
            CREATE UNIQUE INDEX campaigns_once ON campaigns (shop_id, place, outside_id) WHERE outside_id IS NOT NULL;
            ALTER TABLE orders ADD CONSTRAINT orders_campaign FOREIGN KEY (shop_id, campaign_id) REFERENCES campaigns (shop_id, id);
            CREATE INDEX orders_campaign ON orders (shop_id, campaign_id, created_at) WHERE campaign_id IS NOT NULL;
            ALTER TABLE ad_days ADD CONSTRAINT ad_days_sums CHECK (spend >= 0 AND rate > 0 AND amount >= 0 AND amount = round(spend * rate * 100) AND how IN ('read','typed'));
            ALTER TABLE spend_accounts ADD CONSTRAINT spend_accounts_known CHECK (place IN ('meta') AND state IN ('new','ok','refused') AND rate > 0 AND code ~ '^[0-9]{5,30}$');

            CREATE OR REPLACE FUNCTION stamp_ad_day() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF TG_OP = 'UPDATE' AND NEW.currency = OLD.currency AND NEW.how = OLD.how THEN
                        NEW.rate := OLD.rate;
                    END IF;
                    NEW.amount := round(NEW.spend * NEW.rate * 100);
                    NEW.updated_at := clock_timestamp();
                    RETURN NEW;
                END $$;
            CREATE TRIGGER stamp BEFORE INSERT OR UPDATE ON ad_days FOR EACH ROW EXECUTE FUNCTION stamp_ad_day();

            -- Runs as the owner of the tables, because no shop is chosen yet when the clock looks for work.
            CREATE OR REPLACE FUNCTION spend_due(most integer) RETURNS TABLE (shop_id bigint, id bigint)
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ UPDATE public.spend_accounts a SET next_at = now() + interval '1 hour'
                       WHERE a.id IN (SELECT w.id FROM public.spend_accounts w WHERE w.state <> 'refused' AND w.next_at <= now() ORDER BY w.next_at LIMIT most FOR UPDATE SKIP LOCKED)
                      RETURNING a.shop_id, a.id $$;
            REVOKE ALL ON FUNCTION stamp_ad_day(), spend_due(integer) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION spend_due(integer) TO poshora_app;

            ALTER TABLE campaigns ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON campaigns USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            ALTER TABLE ad_days ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON ad_days USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            ALTER TABLE spend_accounts ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON spend_accounts USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            GRANT SELECT, INSERT, UPDATE (name) ON campaigns TO poshora_app;
            GRANT SELECT, INSERT, DELETE, UPDATE (spend, currency, rate, how, by_name, amount) ON ad_days TO poshora_app;
            GRANT SELECT, INSERT, UPDATE, DELETE ON spend_accounts TO poshora_app;
            GRANT UPDATE (campaign_id) ON orders TO poshora_app;
            GRANT USAGE ON SEQUENCE campaigns_id_seq, ad_days_id_seq, spend_accounts_id_seq TO poshora_app;
        SQL);
    }

    public function down(): void
    {
        OlderVersion::refuseIfUsed(['campaigns', 'spend_accounts']);

        DB::unprepared('ALTER TABLE orders DROP CONSTRAINT orders_campaign; DROP INDEX orders_campaign;');
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('campaign_id'));
        foreach (['ad_days', 'spend_accounts', 'campaigns'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::unprepared('DROP FUNCTION stamp_ad_day(), spend_due(integer);');
    }
};
