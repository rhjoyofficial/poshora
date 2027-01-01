<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The ad account of the seller with a key that may make ads. The one that only reads what ads cost is another.
        Schema::create('maker_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name', 120);
            $table->char('currency', 3);
            // What one dollar costs the shop, if the account counts in dollars.
            $table->decimal('rate', 10, 4)->nullable();
            $table->text('secret');
            $table->string('key_end', 4);
            // The pages that may stand as the sender of an ad, and the one that was chosen.
            $table->jsonb('pages');
            $table->string('page_id', 30)->nullable();
            $table->string('state', 7)->default('ok');
            $table->timestampsTz();
        });

        Schema::create('made_ads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('turn_id')->nullable();
            $table->string('by_name', 80);
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('picture_id')->nullable();
            $table->string('text', 500)->nullable();
            $table->bigInteger('day_amount')->nullable();
            $table->smallInteger('days')->nullable();
            $table->string('place', 12)->default('all');
            $table->smallInteger('age_from')->default(18);
            $table->smallInteger('age_to')->default(65);
            $table->string('state', 6)->default('draft');
            $table->string('why', 8)->nullable();
            // What is sent, word for word, fixed when the button was pressed. Asked again with the same key it has to be the same.
            $table->jsonb('frozen')->nullable();
            $table->uuid('once_key')->nullable();
            $table->string('campaign_no', 30)->nullable();
            $table->string('set_no', 30)->nullable();
            $table->string('picture_no', 64)->nullable();
            $table->string('creative_no', 30)->nullable();
            $table->string('ad_no', 30)->nullable();
            // Something stood switched on there and we switched it off; their budget or end is another one than ours.
            $table->boolean('was_on')->default(false);
            $table->boolean('differs')->default(false);
            // The last look found every part switched off; what the owner was told; when to look again at one that was not finished.
            $table->boolean('seen_off')->default(false);
            $table->string('told', 3)->nullable();
            $table->smallInteger('told_times')->default(0);
            $table->timestampTz('look_at')->nullable();
            $table->smallInteger('tries')->default(0);
            $table->timestampTz('next_at')->nullable();
            $table->timestampTz('asked_at')->nullable();
            $table->timestampTz('ended_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['shop_id', 'id']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE maker_accounts ADD CONSTRAINT maker_known CHECK (code ~ '^[0-9]{5,30}$' AND page_id ~ '^[0-9]{5,30}$' AND state IN ('ok','refused') AND jsonb_typeof(pages) = 'array');
            ALTER TABLE maker_accounts ADD CONSTRAINT maker_money CHECK (currency IN ('BDT','USD') AND (currency = 'BDT') = (rate IS NULL) AND rate > 0);

            ALTER TABLE shop_pictures ADD CONSTRAINT pictures_of_shop UNIQUE (shop_id, id);
            ALTER TABLE made_ads ADD CONSTRAINT made_product FOREIGN KEY (shop_id, product_id) REFERENCES products (shop_id, id) ON DELETE CASCADE;
            ALTER TABLE made_ads ADD CONSTRAINT made_picture FOREIGN KEY (shop_id, picture_id) REFERENCES shop_pictures (shop_id, id) ON DELETE SET NULL (picture_id);
            ALTER TABLE made_ads ADD CONSTRAINT made_turn FOREIGN KEY (shop_id, turn_id) REFERENCES design_turns (shop_id, id) ON DELETE SET NULL (turn_id);
            CREATE INDEX made_ads_picture ON made_ads (picture_id) WHERE picture_id IS NOT NULL;
            CREATE INDEX made_ads_turn ON made_ads (turn_id) WHERE turn_id IS NOT NULL;
            CREATE INDEX made_ads_product ON made_ads (product_id);
            CREATE INDEX made_ads_due ON made_ads (next_at) WHERE state = 'asked';
            CREATE INDEX made_ads_look ON made_ads (look_at) WHERE look_at IS NOT NULL;
            -- The same bounds as on the page, so that no other way gets around them.
            ALTER TABLE made_ads ADD CONSTRAINT made_bounds CHECK (day_amount BETWEEN 20000 AND 500000 AND day_amount % 100 = 0 AND days BETWEEN 1 AND 30
                AND age_from BETWEEN 18 AND age_to AND age_to <= 65 AND place IN ('all','dhaka','chattogram','rajshahi','khulna','sylhet','barishal','rangpur','mymensingh'));
            ALTER TABLE made_ads ADD CONSTRAINT made_state CHECK (state IN ('draft','asked','made','failed') AND (why IS NOT NULL) = (state = 'failed')
                AND (state = 'draft') = (asked_at IS NULL) AND (state IN ('made','failed')) = (ended_at IS NOT NULL) AND (state = 'asked') = (next_at IS NOT NULL)
                AND (look_at IS NULL OR state = 'failed') AND told IN ('off','on'));
            ALTER TABLE made_ads ADD CONSTRAINT made_whole CHECK (state = 'draft' OR num_nulls(text, day_amount, days, frozen, once_key) = 0);
            ALTER TABLE made_ads ADD CONSTRAINT made_done CHECK (state <> 'made' OR num_nulls(campaign_no, set_no, picture_no, creative_no, ad_no) = 0);

            CREATE OR REPLACE FUNCTION keep_made_ad() RETURNS trigger
                LANGUAGE plpgsql SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF OLD.state IN ('made','failed') AND NEW.state <> OLD.state THEN
                        RAISE EXCEPTION 'An ad that is over stays so' USING ERRCODE = '23514';
                    END IF;
                    IF OLD.state <> 'draft' AND (NEW.product_id, NEW.text, NEW.day_amount, NEW.days, NEW.place, NEW.age_from, NEW.age_to, NEW.frozen, NEW.once_key, NEW.asked_at)
                        IS DISTINCT FROM (OLD.product_id, OLD.text, OLD.day_amount, OLD.days, OLD.place, OLD.age_from, OLD.age_to, OLD.frozen, OLD.once_key, OLD.asked_at) THEN
                        RAISE EXCEPTION 'What was sent can not be changed' USING ERRCODE = '23514';
                    END IF;
                    IF (OLD.campaign_no IS NOT NULL AND NEW.campaign_no IS DISTINCT FROM OLD.campaign_no) OR (OLD.set_no IS NOT NULL AND NEW.set_no IS DISTINCT FROM OLD.set_no)
                        OR (OLD.picture_no IS NOT NULL AND NEW.picture_no IS DISTINCT FROM OLD.picture_no) OR (OLD.creative_no IS NOT NULL AND NEW.creative_no IS DISTINCT FROM OLD.creative_no)
                        OR (OLD.ad_no IS NOT NULL AND NEW.ad_no IS DISTINCT FROM OLD.ad_no) THEN
                        RAISE EXCEPTION 'Their number for it is known already' USING ERRCODE = '23514';
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER keep BEFORE UPDATE ON made_ads FOR EACH ROW EXECUTE FUNCTION keep_made_ad();

            -- Runs as the owner of the tables, because no shop is chosen yet when the clock looks for work. The job itself takes the row.
            CREATE OR REPLACE FUNCTION ads_to_make(most integer) RETURNS TABLE (shop_id bigint, id bigint)
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT a.shop_id, a.id FROM public.made_ads a WHERE (a.state = 'asked' AND a.next_at <= now()) OR a.look_at <= now() ORDER BY coalesce(a.next_at, a.look_at) LIMIT most $$;
            CREATE OR REPLACE FUNCTION forget_ad_drafts() RETURNS void
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DELETE FROM public.made_ads a WHERE a.state = 'draft' AND a.created_at < now() - interval '30 days' $$;
            REVOKE ALL ON FUNCTION keep_made_ad(), ads_to_make(integer), forget_ad_drafts() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION ads_to_make(integer), forget_ad_drafts() TO poshora_app;

            ALTER TABLE maker_accounts ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON maker_accounts USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            ALTER TABLE made_ads ENABLE ROW LEVEL SECURITY;
            CREATE POLICY own_shop ON made_ads USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            GRANT SELECT, INSERT, UPDATE, DELETE ON maker_accounts, made_ads TO poshora_app;
            GRANT USAGE ON SEQUENCE maker_accounts_id_seq, made_ads_id_seq TO poshora_app;
            SQL);
    }

    public function down(): void
    {
        if (DB::table('maker_accounts')->exists() || DB::table('made_ads')->where('state', '<>', 'draft')->exists()) {
            throw new RuntimeException('Shops make ads here, which the older version does not know. Set ADS_MAKE_DRIVER=off and leave the tables.');
        }
        DB::unprepared('DROP TABLE made_ads, maker_accounts; ALTER TABLE shop_pictures DROP CONSTRAINT pictures_of_shop; DROP FUNCTION keep_made_ad(), ads_to_make(integer), forget_ad_drafts();');
    }
};
