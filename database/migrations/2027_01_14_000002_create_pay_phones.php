<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A phone of the shop that tells which money came, as the wallets write it in their messages. */
return new class extends Migration
{
    private const TABLES = ['pay_phones', 'pay_phone_codes', 'pay_texts'];

    public function up(): void
    {
        Schema::create('pay_phones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            // The key itself is only on the phone.
            $table->char('key_hash', 64)->unique();
            $table->timestampTz('heard_at')->nullable();
            // A wallet wrote something that the app does not know. The text itself never comes here.
            $table->timestampTz('strange_at')->nullable();
            $table->string('strange_how', 10)->nullable();
            // Whether the phone lets the app see messages. It can be alive and deaf.
            $table->boolean('reads')->nullable();
            $table->timestampTz('off_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->unique(['shop_id', 'id']);
        });

        Schema::create('pay_phone_codes', function (Blueprint $table) {
            $table->id();
            // A new code puts an end to the one before.
            $table->foreignId('shop_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('code_hash', 64)->unique();
            $table->timestampTz('ends_at');
        });

        Schema::create('pay_texts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('phone_id');
            $table->string('how', 10);
            $table->string('trx', 40);
            $table->bigInteger('came');
            $table->string('sender_end', 4)->nullable();
            $table->timestampTz('sent_at');
            $table->timestampTz('created_at')->useCurrent();
            $table->foreign(['shop_id', 'phone_id'])->references(['shop_id', 'id'])->on('pay_phones')->cascadeOnDelete();
            $table->index('created_at');
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE pay_texts ADD COLUMN trx_key text GENERATED ALWAYS AS (public.trx_key(trx)) STORED;
            CREATE UNIQUE INDEX texts_one_trx ON pay_texts (shop_id, how, trx_key);
            ALTER TABLE pay_texts ADD CONSTRAINT texts_words CHECK (how IN ('bkash','nagad','rocket','upay','cellfin','bank') AND trx ~ '^[A-Z0-9/-]{4,40}$' AND came > 0 AND (sender_end IS NULL OR sender_end ~ '^[0-9]{3,4}$'));

            -- Whose key it is. The door knows no shop before it has asked this.
            CREATE OR REPLACE FUNCTION pay_phone(hash text) RETURNS TABLE (shop_id bigint, id bigint)
                LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ SELECT p.shop_id, p.id FROM public.pay_phones p WHERE p.key_hash = hash AND p.off_at IS NULL $$;

            -- The only way to a new phone: a code that the owner has made, used once.
            CREATE OR REPLACE FUNCTION join_pay_phone(code text, hash text, called text) RETURNS TABLE (shop_id bigint, id bigint)
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DECLARE c public.pay_phone_codes;
                BEGIN
                    -- A shop with enough phones keeps its code: they take one off and try again.
                    SELECT x.* INTO c FROM public.pay_phone_codes x WHERE x.code_hash = code AND x.ends_at > clock_timestamp() FOR UPDATE;
                    IF FOUND AND (SELECT count(*) FROM public.pay_phones p WHERE p.shop_id = c.shop_id AND p.off_at IS NULL) >= 5 THEN
                        RETURN QUERY SELECT c.shop_id, 0::bigint;
                        RETURN;
                    END IF;
                    DELETE FROM public.pay_phone_codes x WHERE x.code_hash = code RETURNING x.* INTO c;
                    IF NOT FOUND OR c.ends_at <= clock_timestamp()
                       OR NOT EXISTS (SELECT FROM public.shop_members m WHERE m.shop_id = c.shop_id AND m.user_id = c.user_id AND m.role = 'owner' AND m.status = 'active')
                       OR NOT EXISTS (SELECT FROM public.shops s WHERE s.id = c.shop_id AND s.status <> 'closed') THEN
                        RETURN;
                    END IF;
                    RETURN QUERY INSERT INTO public.pay_phones AS n (shop_id, name, key_hash) VALUES (c.shop_id, called, hash) RETURNING n.shop_id, n.id;
                END $$;

            -- "By itself" means that a phone of this shop has said the same sum. The key is read from the old line: in the new one it is not worked out yet.
            CREATE OR REPLACE FUNCTION phone_said_so() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    IF NOT EXISTS (SELECT FROM public.pay_texts t JOIN public.pay_phones p ON p.id = t.phone_id AND p.off_at IS NULL WHERE t.shop_id = NEW.shop_id AND t.how = NEW.how AND t.trx_key = OLD.trx_key AND t.came = NEW.came) THEN
                        RAISE EXCEPTION 'No phone has said that this money came' USING ERRCODE = 'PS009';
                    END IF;
                    RETURN NEW;
                END $$;
            CREATE TRIGGER by_itself BEFORE UPDATE ON pay_claims FOR EACH ROW WHEN (NEW.by_itself AND NOT OLD.by_itself) EXECUTE FUNCTION phone_said_so();

            -- A phone may be taken off because somebody else has its key. Then nothing it has said is worth anything,
            -- and it must not stand in the way of the true message either.
            CREATE OR REPLACE FUNCTION forget_phone() RETURNS trigger
                LANGUAGE plpgsql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ BEGIN
                    DELETE FROM public.pay_texts t WHERE t.shop_id = NEW.shop_id AND t.phone_id = NEW.id;
                    RETURN NULL;
                END $$;
            CREATE TRIGGER forget_phone AFTER UPDATE ON pay_phones FOR EACH ROW WHEN (NEW.off_at IS NOT NULL AND OLD.off_at IS NULL) EXECUTE FUNCTION forget_phone();

            CREATE OR REPLACE FUNCTION forget_pay_texts() RETURNS void
                LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public, pg_temp
                AS $$ DELETE FROM public.pay_texts t WHERE t.created_at < now() - interval '30 days';
                      DELETE FROM public.pay_phone_codes c WHERE c.ends_at < now() $$;

            REVOKE ALL ON FUNCTION pay_phone(text), join_pay_phone(text, text, text), phone_said_so(), forget_phone(), forget_pay_texts() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION pay_phone(text), join_pay_phone(text, text, text), forget_pay_texts() TO poshora_app;
            GRANT SELECT ON pay_phones TO poshora_app;
            GRANT UPDATE (heard_at, strange_at, strange_how, reads, off_at) ON pay_phones TO poshora_app;
            GRANT SELECT, INSERT, DELETE ON pay_phone_codes TO poshora_app;
            GRANT SELECT, INSERT ON pay_texts TO poshora_app;
            GRANT USAGE ON SEQUENCE pay_phone_codes_id_seq, pay_texts_id_seq TO poshora_app;
        SQL);

        foreach (self::TABLES as $table) {
            DB::unprepared("
                ALTER TABLE $table ENABLE ROW LEVEL SECURITY;
                CREATE POLICY own_shop ON $table USING (shop_id = current_shop()) WITH CHECK (shop_id = current_shop());
            ");
        }
    }

    public function down(): void
    {
        if (DB::table('pay_phones')->exists()) {
            throw new RuntimeException('There are phones that the older version does not know.');
        }

        DB::unprepared('DROP TRIGGER by_itself ON pay_claims; DROP TABLE pay_texts, pay_phone_codes, pay_phones; DROP FUNCTION pay_phone(text), join_pay_phone(text, text, text), phone_said_so(), forget_phone(), forget_pay_texts();');
    }
};
