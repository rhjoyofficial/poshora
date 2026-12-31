<?php

namespace Tests\Feature;

use App\Modules\Ads\Models\AdAccount;
use App\Modules\Ads\Models\AdDay;
use App\Modules\Ads\Models\AdEvent;
use App\Modules\Ads\Models\Campaign;
use App\Modules\Ads\Models\SpendAccount;
use App\Modules\Buying\Actions\Buy;
use App\Modules\Buying\Models\Supplier;
use App\Modules\Catalogue\Models\Category;
use App\Modules\Catalogue\Models\Photo;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Couriers\Models\CourierAccount;
use App\Modules\Couriers\Models\CourierMessage;
use App\Modules\Couriers\Models\Parcel;
use App\Modules\Design\Models\OwnPage;
use App\Modules\Design\Models\Turn;
use App\Modules\Design\Models\Version;
use App\Modules\Domains\Models\Domain;
use App\Modules\Help\HelpMessage;
use App\Modules\Import\Models\Import;
use App\Modules\Import\Models\ImportRow;
use App\Modules\Inbox\Models\Chat;
use App\Modules\Inbox\Models\ChatMessage;
use App\Modules\Inbox\Models\InboxLine;
use App\Modules\Messages\Models\MessageText;
use App\Modules\Messages\Models\NoMessage;
use App\Modules\Messages\Models\SentMessage;
use App\Modules\Orders\Actions\PlaceOrder;
use App\Modules\Orders\Actions\TagOrder;
use App\Modules\Orders\Actions\TakePayment;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Models\Coupon;
use App\Modules\Orders\Models\Customer;
use App\Modules\Orders\Models\CustomerNote;
use App\Modules\Orders\Models\FollowUp;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\Models\Tag;
use App\Modules\Orders\Models\UnfinishedOrder;
use App\Modules\Payments\Models\PayAccount;
use App\Modules\Payments\Models\PayBack;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Payouts\Models\Payout;
use App\Modules\Payouts\Models\PayoutAccept;
use App\Modules\Payouts\Models\PayoutColumns;
use App\Modules\Payouts\Models\PayoutLine;
use App\Modules\Plans\Models\Bill;
use App\Modules\Profit\Models\CostEntry;
use App\Modules\Profit\Models\OrderCost;
use App\Modules\Returns\Models\ReturnCheck;
use App\Modules\Returns\Models\ReturnPhoto;
use App\Modules\Returns\Models\ReturnRequest;
use App\Modules\Reviews\Review;
use App\Modules\Shopfront\Models\LandingPage;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\Models\Sheet;
use App\Modules\Stock\Models\SheetCount;
use App\Modules\Stock\StockBook;
use App\Modules\Writing\Models\Writing;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Page;
use LogicException;
use stdClass;
use Tests\TestCase;

final class ShopSeparationTest extends TestCase
{
    public function test_the_website_role_cannot_switch_the_rules_off(): void
    {
        $role = DB::selectOne('select current_user as name, rolsuper, rolbypassrls from pg_roles where rolname = current_user');

        $this->assertSame('poshora_app', $role->name);
        $this->assertFalse($role->rolsuper);
        $this->assertFalse($role->rolbypassrls);
        $this->assertSame(0, DB::table('pg_tables')->where('tableowner', 'poshora_app')->count());
    }

    /** A new shop table without rules fails here, before anybody can use it. */
    public function test_every_table_with_a_shop_has_row_rules(): void
    {
        $tables = DB::select(<<<'SQL'
            select c.relname as name, c.relrowsecurity as rules
            from pg_class c
            join pg_namespace n on n.oid = c.relnamespace and n.nspname = 'public'
            join pg_attribute a on a.attrelid = c.oid and a.attname = 'shop_id' and not a.attisdropped
            where c.relkind in ('r', 'p')
        SQL);

        $this->assertGreaterThanOrEqual(3, count($tables));
        foreach ($tables as $table) {
            $this->assertTrue($table->rules, "$table->name has no row rules");

            $rules = DB::table('pg_policies')->where('tablename', $table->name)->get(['policyname', 'qual', 'with_check']);
            $this->assertNotEmpty($rules, $table->name);
            foreach ($rules as $rule) {
                foreach (array_filter([$rule->qual, $rule->with_check]) as $text) {
                    // Word for word, so a rule cannot be made wider by an "or".
                    $this->assertContains($text, [
                        '(shop_id = current_shop())',
                        '((shop_id IS NULL) OR (shop_id = current_shop()))',
                        '((current_shop() IS NULL) AND (user_id = current_person()))',
                    ], "$table->name, $rule->policyname");
                }
            }
        }

        // A view reads with its owner's rights and would walk around the rules.
        $this->assertSame(0, DB::table('pg_views')->where('schemaname', 'public')->count());
        $this->assertSame(0, DB::table('pg_matviews')->where('schemaname', 'public')->count());
    }

    public function test_raw_sql_sees_only_the_chosen_shop_in_every_table(): void
    {
        $mine = $this->shop($this->person());
        $other = $this->shop($this->person('+8801712000002', 'Karim'), 'karim-store');
        $tenant = app(Tenant::class);

        $tenant->run($other, fn () => Member::query()->firstOrFail()->adjustments()->create(['permission' => 'orders', 'allowed' => false]));
        $tenant->run($other, fn () => Domain::query()->create(['host' => 'www.karim.com', 'started_at' => now()]));

        $tenant->run($other, function (): void {
            $product = Product::query()->create(['name' => 'Shirt', 'category_id' => Category::query()->create(['name' => 'Men'])->id]);
            Photo::query()->create(['product_id' => $product->id, 'path' => 'x', 'width' => 1, 'height' => 1]);
            $variant = Variant::query()->create(['product_id' => $product->id, 'price' => 100]);
            app(StockBook::class)->move($variant->id, Kind::Opening, 2);
            app(StockBook::class)->hold(['order', 1], [$variant->id => 1]);

            $product->tags()->attach(Tag::query()->create(['kind' => 'product', 'name' => 'Eid'])->id);
            $product->update(['status' => 'live']);
            LandingPage::query()->create(['product_id' => $product->id, 'slug' => 'shirt', 'headline' => 'Shirt']);
            Coupon::query()->create(['code' => 'ABC', 'kind' => 'taka', 'value' => 100]);
            UnfinishedOrder::query()->create(['once_key' => Str::uuid(), 'phone' => '+8801712000009', 'basket' => []]);
            Shop::query()->whereKey(app(Tenant::class)->shopId())->update(['status' => 'live']);
            ShopFront::mine()->update(['delivery_dhaka' => 0, 'delivery_outside' => 0]);
        });
        $tenant->run($other, fn () => app(PlaceOrder::class)(
            Basket::of([Variant::query()->value('id') => 1]),
            new Buyer('Rahim', '+8801712000008', 'Road 1', 'dhaka'), (string) Str::uuid(), 100,
        ));
        $tenant->run($other, function (): void {
            app(TagOrder::class)((int) Order::query()->value('id'), ['Gift']);
            FollowUp::query()->create(['order_id' => Order::query()->value('id'), 'due_on' => now()->format('Y-m-d')]);
            app(Tenant::class)->actAs((int) Member::query()->value('user_id'));
            HelpMessage::query()->create(['from_us' => false, 'body' => 'How do I print a bill?']);
            app(Tenant::class)->actAs(null);
            app(TakePayment::class)((int) Order::query()->value('id'), 100, 'cash', null, (string) Str::uuid());
            CustomerNote::query()->create(['customer_id' => Customer::query()->value('id'), 'text' => 'Calls back after five']);

            $account = CourierAccount::query()->create([
                'courier' => 'steadfast', 'keys' => ['api_key' => 'x', 'secret_key' => 'y'], 'key_end' => 'x',
                'door' => 'd', 'door_hash' => hash('sha256', 'd'), 'door_secret' => 's',
            ]);
            CourierMessage::query()->create(['account_id' => $account->id, 'key' => hash('sha256', 'm')]);
            $pay = PayAccount::query()->create(['how' => 'bkash', 'keys' => ['app_key' => 'x'], 'key_end' => 'x']);
            $try = PayTry::query()->create(['order_id' => Order::query()->value('id'), 'account_id' => $pay->id, 'invoice' => 'P1', 'once_key' => Str::uuid(), 'amount' => 100]);
            $try->update(['state' => 'paying', 'payment_id' => 'x', 'tried_at' => now()]);
            $try->update(['state' => 'paid', 'trx_id' => 'x', 'paid_at' => now()]);
            $bill = Bill::query()->create(['once_key' => Str::uuid(), 'plan' => 'khata', 'months' => 1])->refresh();
            $paid = PayTry::query()->create(['bill_id' => $bill->id, 'invoice' => 'P2', 'once_key' => Str::uuid(), 'amount' => $bill->amount]);
            $paid->update(['state' => 'paying', 'payment_id' => 'y', 'tried_at' => now()]);
            $paid->update(['state' => 'paid', 'trx_id' => 'y', 'paid_at' => now()]);
            DB::select('select settle_bill(?)', [$paid->id]);
            DB::table('plan_warnings')->insert(['shop_id' => $bill->shop_id, 'kind' => 'over', 'about' => '2027-01']);
            PayBack::query()->create(['try_id' => $try->id, 'once_key' => Str::uuid(), 'amount' => 100]);
            Order::query()->update(['state' => 'confirmed']);
            Parcel::query()->create(['order_id' => Order::query()->value('id'), 'account_id' => $account->id, 'courier' => 'steadfast', 'ref' => 'r']);
            MessageText::query()->create(['news' => 'sent', 'text' => 'x']);
            SentMessage::query()->create(['order_id' => Order::query()->value('id'), 'news' => 'confirmed', 'text' => 'x', 'parts' => 1]);
            NoMessage::stop('+8801712000008', 'shop');
            AdAccount::query()->create(['place' => 'meta', 'code' => '123456789012345']);
            AdEvent::query()->create(['order_id' => Order::query()->value('id'), 'place' => 'meta', 'wait_confirm' => false]);
            $import = Import::query()->create(['source' => 'site', 'place' => 'https://old.example/', 'state' => 'ready']);
            ImportRow::query()->create(['import_id' => $import->id, 'key' => 'k', 'name' => 'Honey', 'about' => []]);
            app(Buy::class)([
                'day' => now()->format('Y-m-d'), 'supplier_id' => Supplier::query()->create(['name' => 'Habib'])->id, 'transport' => 0, 'paid' => 0, 'how' => null, 'bill' => null, 'note' => null,
            ], [Variant::query()->value('id') => ['quantity' => 1, 'amount' => 100]], (string) Str::uuid());
            CostEntry::query()->create(['once_key' => Str::uuid(), 'day' => now()->format('Y-m-d'), 'kind' => 'rent', 'amount' => 100]);
            OrderCost::query()->create(['order_id' => Order::query()->value('id'), 'source' => 'person', 'amount' => 100]);
            Writing::query()->create(['kind' => 'product', 'user_id' => DB::table('shop_members')->value('user_id')]);
            $payout = Payout::query()->create(['courier' => 'steadfast', 'reference' => 'P-1', 'day' => now()->format('Y-m-d'), 'received' => 0, 'file_name' => 'x', 'file_hash' => hash('sha256', 'x'), 'sheet' => []]);
            PayoutLine::query()->create(['payout_id' => $payout->id, 'place' => 1, 'collected' => 0, 'charge' => 0, 'fee' => 0, 'paid' => 0, 'faults' => []]);
            PayoutColumns::query()->create(['courier' => 'steadfast', 'columns' => []]);
            PayoutAccept::query()->create(['parcel_id' => Parcel::query()->value('id'), 'amount' => 1, 'why' => 'x']);
            foreach (['packed', 'sent', 'delivered'] as $step) {
                Order::query()->update(['state' => $step]);
            }
            $asked = ReturnRequest::query()->create(['order_id' => Order::query()->value('id'), 'kind' => 'return', 'reason' => 'fit', 'pieces' => [Variant::query()->value('id') => 1]]);
            ReturnPhoto::query()->create(['order_id' => $asked->order_id, 'request_id' => $asked->id, 'name' => 'x']);
            Review::query()->create(['order_id' => Order::query()->value('id'), 'product_id' => Product::query()->value('id'), 'stars' => 5, 'name' => 'Labonee']);
            Order::query()->update(['state' => 'returned']);
            ReturnCheck::query()->create(['order_id' => Order::query()->value('id'), 'variant_id' => Variant::query()->value('id'), 'good' => 1, 'damaged' => 0, 'missing' => 0, 'wrong' => 0]);
            OwnPage::query()->create(['position' => 0, 'address' => 'about', 'title' => 'About', 'text' => 'x', 'foot' => true]);
            Version::query()->create(['sign' => 'x', 'design' => []]);
            $turn = Turn::query()->create(['user_id' => DB::table('shop_members')->value('user_id'), 'by_name' => 'Karim', 'way' => 'chat', 'said' => 'x', 'base' => 'x']);
            DB::table('design_offers')->insert(['shop_id' => $turn->shop_id, 'turn_id' => $turn->id, 'kind' => 'show', 'product_id' => Product::query()->value('id'), 'after' => 1]);
            $sheet = Sheet::query()->create(['by_name' => 'Karim']);
            SheetCount::query()->create(['sheet_id' => $sheet->id, 'variant_id' => Variant::query()->value('id'), 'hand' => Str::uuid(), 'pieces' => 1]);
            $campaign = Campaign::query()->create(['place' => 'other', 'name' => 'Eid']);
            AdDay::query()->create(['campaign_id' => $campaign->id, 'day' => now()->format('Y-m-d'), 'spend' => '1', 'currency' => 'BDT', 'rate' => '1', 'amount' => 0, 'how' => 'typed']);
            $line = InboxLine::query()->create(['place' => 'whatsapp', 'outside_id' => (string) (100000 + $turn->shop_id), 'name' => 'Page', 'secret' => 'x']);
            Chat::query()->create(['line_id' => $line->id, 'person' => 'gone'])->delete();
            DB::select('select change_chat_message(?, ?, null, ?, null, now())', [$line->id, '1', 'not-here-yet']);
            $chat = Chat::query()->create(['line_id' => $line->id, 'person' => '1']);
            ChatMessage::query()->create(['chat_id' => $chat->id, 'from_us' => false, 'kind' => 'text', 'body' => 'x', 'state' => 'here']);
            // Also puts a row in the count of answers.
            ChatMessage::query()->create(['chat_id' => $chat->id, 'once_key' => (string) Str::uuid(), 'from_us' => true, 'kind' => 'text', 'body' => 'x', 'state' => 'sent']);
            SpendAccount::query()->create(['place' => 'meta', 'code' => '12345', 'secret' => 'x', 'key_end' => 'x', 'rate' => '1']);
            DB::table('credit_moves')->insert(['shop_id' => $turn->shop_id, 'kind' => 'start', 'amount' => 10]);
        });

        foreach ($this->shopTables() as $table) {
            $tenant->enter($other);
            $this->assertGreaterThan(0, DB::table($table)->count(), "$table should have a row to protect");

            $tenant->enter($mine);
            $this->assertSame(0, DB::table($table)->where('shop_id', $other->id)->count(), $table);

            $tenant->enter(null);
            $this->assertSame(0, DB::table($table)->count(), "$table must be empty when no shop is chosen");
        }
    }

    /** @return list<string> every table that belongs to a shop, also the ones added later */
    private function shopTables(): array
    {
        return array_values(array_map(fn (stdClass $row) => (string) $row->name, DB::select(<<<'SQL'
            select c.relname as name from pg_class c
            join pg_namespace n on n.oid = c.relnamespace and n.nspname = 'public'
            join pg_attribute a on a.attrelid = c.oid and a.attname = 'shop_id' and not a.attisdropped
            where c.relkind in ('r', 'p')
        SQL)));
    }

    public function test_an_open_shop_does_not_show_the_persons_seat_elsewhere(): void
    {
        $user = $this->person();
        $mine = $this->shop($user);
        $this->shop($user, 'second-shop');
        $tenant = app(Tenant::class);
        $tenant->actAs($user->id);

        $this->assertSame(2, DB::table('shop_members')->count());
        $tenant->enter($mine);
        $this->assertSame(1, DB::table('shop_members')->count());
    }

    public function test_the_database_stamps_who_and_when_in_the_log(): void
    {
        $user = $this->person();
        $other = $this->person('+8801712000002');
        $shop = $this->shop($user);
        $tenant = app(Tenant::class);
        $tenant->actAs($user->id);
        $tenant->enter($shop);

        DB::table('audit_entries')->insert(['shop_id' => $shop->id, 'action' => 'false.line', 'user_id' => $other->id, 'created_at' => '2020-01-01']);

        $line = DB::table('audit_entries')->where('action', 'false.line')->sole();
        $this->assertSame($user->id, $line->user_id);
        $this->assertStringNotContainsString('2020', $line->created_at);
    }

    public function test_an_unknown_shop_and_a_strangers_shop_answer_the_same(): void
    {
        $this->shop($this->person());
        $this->actingAs($this->person('+8801712000002'));

        $real = $this->get('/s/rongdhonu')->assertNotFound();
        $none = $this->get('/s/rongdhonX')->assertNotFound();

        $same = fn (string $text) => str_replace('rongdhonu', 'rongdhonX', $text);
        $this->assertSame($same((string) $none->getContent()), $same((string) $real->getContent()));
        $this->assertSame($none->headers->get('Vary'), $real->headers->get('Vary'));

        foreach ([[], ['Accept' => 'application/json']] as $headers) {
            foreach ([['GET', ''], ['GET', '/staff'], ['POST', '/staff'], ['PATCH', '/staff/1'], ['DELETE', '/staff/1'], ['PUT', '']] as [$method, $path]) {
                $answers = [];
                foreach (['rongdhonu', 'rongdhonX'] as $slug) {
                    $answer = $this->call($method, "/s/$slug$path", server: $this->transformHeadersToServerVars($headers));
                    $names = array_diff($answer->headers->keys(), ['x-ratelimit-remaining']);
                    sort($names);
                    $answers[] = [$answer->getStatusCode(), $names, $same((string) $answer->getContent())];
                }
                $this->assertSame(404, $answers[0][0], "$method $path");
                $this->assertSame($answers[0], $answers[1], "$method $path");
            }
        }
        $this->get('/nothing-here')->assertNotFound()->assertInertia(fn (Page $page) => $page->component('problem')->has('texts.problem.404'));
    }

    public function test_raw_sql_cannot_write_into_another_shop(): void
    {
        $mine = $this->shop($this->person());
        $other = $this->shop($this->person('+8801712000002'), 'karim-store');
        app(Tenant::class)->enter($mine);

        $this->assertSame(0, DB::table('shop_members')->where('shop_id', $other->id)->update(['role' => 'packer']));
        $this->assertSame(0, DB::table('shops')->where('id', $other->id)->update(['name' => 'Taken']));

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('row-level security');
        DB::table('shop_members')->insert(['shop_id' => $other->id, 'phone' => '+8801712000009', 'role' => 'manager', 'status' => 'invited']);
    }

    public function test_a_model_refuses_to_work_without_a_shop(): void
    {
        $this->expectException(LogicException::class);
        Member::query()->count();
    }

    public function test_the_shop_is_put_back_after_a_failure(): void
    {
        $mine = $this->shop($this->person());
        $other = $this->shop($this->person('+8801712000002'), 'karim-store');
        $tenant = app(Tenant::class);
        $tenant->enter($mine);

        try {
            $tenant->run($other, fn () => DB::transaction(fn () => DB::statement('select 1/0')));
            $this->fail('The broken statement should have failed.');
        } catch (QueryException) {
        }

        $this->assertSame($mine->id, $tenant->shopId());
        $this->assertSame($mine->id, DB::scalar('select current_shop()'));
    }

    public function test_a_queue_job_starts_without_the_last_jobs_shop(): void
    {
        app(Tenant::class)->enter($this->shop($this->person()));

        Queue::push(function (): void {
            cache()->put('shop_in_job', DB::scalar('select current_shop()') ?? 'none');
        });

        $this->assertSame('none', cache('shop_in_job'));
    }

    public function test_the_change_log_cannot_be_edited(): void
    {
        app(Tenant::class)->enter($this->shop($this->person()));

        foreach (['update audit_entries set action = \'x\'', 'delete from audit_entries', 'truncate audit_entries'] as $sql) {
            try {
                DB::transaction(fn () => DB::statement($sql));
                $this->fail("$sql should have been refused.");
            } catch (QueryException $e) {
                $this->assertStringContainsString('permission denied', $e->getMessage());
            }
        }
    }

    public function test_a_stranger_gets_not_found_for_a_shop_that_exists(): void
    {
        $this->shop($this->person());
        $stranger = $this->person('+8801712000002');

        $this->actingAs($stranger)->get('/s/rongdhonu')->assertNotFound();
        $this->actingAs($stranger)->get('/s/rongdhonu/staff')->assertNotFound();
        $this->actingAs($stranger)->get('/s/no-such-shop')->assertNotFound();
    }

    public function test_a_member_of_another_shop_cannot_be_changed(): void
    {
        $owner = $this->person();
        $this->shop($owner);
        $other = $this->shop($this->person('+8801712000002'), 'karim-store');
        $victim = $this->seat($other, $this->person('+8801712000003'), Role::Packer);

        $this->actingAs($owner)->patch("/s/rongdhonu/staff/$victim->id", ['role' => 'manager', 'on' => []])->assertNotFound();
        $this->actingAs($owner)->delete("/s/rongdhonu/staff/$victim->id")->assertNotFound();

        $this->assertSame(Role::Packer, app(Tenant::class)->run($other, fn () => $victim->refresh()->role));
    }
}
