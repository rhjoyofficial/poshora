<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Messages to buyers that go by themselves, for each kind of news that the shop has switched on. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('auto_news', function (Blueprint $table) {
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('news', 10);
            $table->timestampTz('created_at')->default(DB::raw('clock_timestamp()'));
            $table->primary(['shop_id', 'news']);
        });

        // What is about to be told. A line goes when it was told, or when it is no news any more.
        Schema::create('news_due', function (Blueprint $table) {
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->string('news', 10);
            $table->timestampTz('created_at')->useCurrent();
            $table->timestampTz('due_at');
            $table->primary(['order_id', 'news']);
            $table->foreign(['shop_id', 'order_id'])->references(['shop_id', 'id'])->on('orders')->cascadeOnDelete();
            $table->index('due_at');
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE auto_news ADD CONSTRAINT auto_news_kind CHECK (news IN ('confirmed','sent','delivered','ask'));

            -- An order moves in many ways: by hand, by the courier, by a list. Here all of them come by.
            -- Two minutes are left to put a wrong tap right.
            CREATE OR REPLACE FUNCTION note_news() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE which text := CASE NEW.state
                        WHEN 'new' THEN CASE WHEN TG_OP = 'INSERT' THEN 'ask' END
                        WHEN 'confirmed' THEN CASE WHEN TG_OP = 'INSERT' OR OLD.state = 'new' THEN 'confirmed' END
                        WHEN 'packed' THEN CASE WHEN TG_OP = 'INSERT' OR OLD.state = 'new' THEN 'confirmed' END
                        -- When a wrong "delivered" is put right, only if it was sent today, and since the shop tells this by itself. Who was told is not told again.
                        WHEN 'sent' THEN CASE WHEN TG_OP = 'INSERT' OR OLD.state NOT IN ('delivered','returned')
                                                OR EXISTS (SELECT FROM public.order_events e JOIN public.auto_news a ON a.shop_id = e.shop_id AND a.news = 'sent'
                                                            WHERE e.order_id = NEW.id AND e.kind = 'sent' AND e.created_at > greatest(a.created_at, clock_timestamp() - interval '1 day')) THEN 'sent' END
                        WHEN 'delivered' THEN 'delivered' END;
                BEGIN
                    IF which IS NOT NULL AND EXISTS (SELECT FROM public.auto_news a WHERE a.shop_id = NEW.shop_id AND a.news = which) THEN
                        INSERT INTO public.news_due (shop_id, order_id, news, created_at, due_at) VALUES (NEW.shop_id, NEW.id, which, clock_timestamp(), clock_timestamp() + interval '2 minutes')
                            ON CONFLICT (order_id, news) DO UPDATE SET created_at = excluded.created_at, due_at = excluded.due_at;
                    END IF;
                    RETURN NULL;
                END $$;
            CREATE TRIGGER news_new AFTER INSERT ON orders FOR EACH ROW EXECUTE FUNCTION note_news();
            CREATE TRIGGER news_step AFTER UPDATE ON orders FOR EACH ROW WHEN (OLD.state IS DISTINCT FROM NEW.state) EXECUTE FUNCTION note_news();

            -- Nobody is woken up by an order. What comes in the night waits for the morning, and what is older than a day is no news.
            -- Each line is given out again after a quarter of an hour, if whoever had it did not finish.
            CREATE OR REPLACE FUNCTION news_to_tell(most integer, at timestamptz DEFAULT now()) RETURNS TABLE (shop_id bigint, order_id bigint, news text)
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DELETE FROM public.news_due d WHERE d.created_at < at - interval '1 day';
                      UPDATE public.news_due d SET due_at = at + interval '15 minutes'
                       WHERE extract(hour FROM at AT TIME ZONE 'Asia/Dhaka') BETWEEN 8 AND 21
                         AND (d.order_id, d.news) IN (SELECT w.order_id, w.news FROM public.news_due w WHERE w.due_at <= at ORDER BY w.due_at LIMIT most FOR UPDATE SKIP LOCKED)
                      RETURNING d.shop_id, d.order_id, d.news::text $$;

            -- The owner hears it once when little is left, and once when nothing is. Who never paid in only hears the last one.
            CREATE OR REPLACE FUNCTION wallets_to_tell() RETURNS TABLE (shop_id bigint, how text)
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT w.shop_id, CASE WHEN w.balance < public.use_price('sms') THEN 'empty' ELSE 'low' END
                        FROM public.wallets w JOIN public.shops s ON s.id = w.shop_id AND s.status <> 'closed'
                       WHERE (w.balance < public.use_price('sms') AND w.told IS DISTINCT FROM 'empty')
                          OR (w.balance < 2000 AND w.told IS NULL AND EXISTS (SELECT FROM public.wallet_moves m WHERE m.shop_id = w.shop_id AND m.kind = 'paid_in')) $$;

            -- Anybody can order with the number of somebody else. So no number is asked for money by itself more than
            -- once a day, whatever shop it is, and a shop asks only so many. The seller can still ask by hand.
            CREATE INDEX sent_by_phone ON sent_messages (phone, created_at);
            CREATE OR REPLACE FUNCTION asked_today(phones text[]) RETURNS SETOF text
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT DISTINCT m.phone::text FROM public.sent_messages m WHERE m.phone = ANY (phones) AND m.news = 'ask' AND m.state NOT IN ('failed','stopped') AND m.created_at > now() - interval '1 day' $$;

            REVOKE ALL ON FUNCTION note_news(), news_to_tell(integer, timestamptz), wallets_to_tell(), asked_today(text[]) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION news_to_tell(integer, timestamptz), wallets_to_tell(), asked_today(text[]) TO poshora_app;
            GRANT SELECT, INSERT, DELETE ON auto_news TO poshora_app;
            GRANT SELECT, DELETE ON news_due TO poshora_app;
        SQL);

        foreach (['auto_news', 'news_due'] as $table) {
            DB::unprepared("
                ALTER TABLE $table ENABLE ROW LEVEL SECURITY;
                CREATE POLICY own_shop ON $table USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            ");
        }
    }

    public function down(): void
    {
        DB::unprepared('
            DROP TRIGGER news_new ON orders;
            DROP TRIGGER news_step ON orders;
            DROP FUNCTION note_news(), news_to_tell(integer, timestamptz), wallets_to_tell(), asked_today(text[]);
            DROP INDEX sent_by_phone;
            DROP TABLE news_due, auto_news;
        ');
    }
};
