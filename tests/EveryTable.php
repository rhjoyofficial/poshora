<?php

namespace Tests;

use App\Modules\AdMaking\Models\MadeAd;
use App\Modules\AdMaking\Models\MakerAccount;
use App\Modules\Ads\Models\AdAccount;
use App\Modules\Ads\Models\AdDay;
use App\Modules\Ads\Models\AdEvent;
use App\Modules\Ads\Models\Campaign;
use App\Modules\Ads\Models\SpendAccount;
use App\Modules\Bookings\Booking;
use App\Modules\Buying\Actions\Buy;
use App\Modules\Buying\Models\Supplier;
use App\Modules\Calls\Models\Call;
use App\Modules\Calls\Models\CallSound;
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
use App\Modules\Help\SupportLook;
use App\Modules\Import\Models\Import;
use App\Modules\Import\Models\ImportRow;
use App\Modules\Inbox\Models\Chat;
use App\Modules\Inbox\Models\ChatMessage;
use App\Modules\Inbox\Models\InboxLine;
use App\Modules\Leaving\Models\Export;
use App\Modules\Messages\AutoNews;
use App\Modules\Messages\Enums\News;
use App\Modules\Messages\Models\MessageText;
use App\Modules\Messages\Models\NoMessage;
use App\Modules\Messages\Models\SentMessage;
use App\Modules\Names\Models\BoughtName;
use App\Modules\News\Post;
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
use App\Modules\Payments\Models\PayClaim;
use App\Modules\Payments\Models\PayNumber;
use App\Modules\Payments\Models\PayPhone;
use App\Modules\Payments\Models\PayText;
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
use App\Modules\Shopfront\Models\ShopPicture;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\Models\Sheet;
use App\Modules\Stock\Models\SheetCount;
use App\Modules\Stock\StockBook;
use App\Modules\Woo\Models\WooGood;
use App\Modules\Woo\Models\WooOrder;
use App\Modules\Woo\Models\WooShop;
use App\Modules\Writing\Models\Writing;
use App\Support\Tenancy\Tenant;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/** Puts at least one row into every table that belongs to a shop. */
trait EveryTable
{
    private function fillEveryTable(Shop $other): void
    {
        $tenant = app(Tenant::class);
        $tenant->run($other, fn () => Member::query()->firstOrFail()->adjustments()->create(['permission' => 'orders', 'allowed' => false]));
        $tenant->run($other, fn () => Domain::query()->create(['host' => 'www.karim.com', 'started_at' => now()]));

        $tenant->run($other, function (): void {
            $product = Product::query()->create(['name' => 'Shirt', 'category_id' => Category::query()->create(['name' => 'Men'])->id]);
            Photo::query()->create(['product_id' => $product->id, 'path' => 'x', 'width' => 1, 'height' => 1]);
            $variant = Variant::query()->create(['product_id' => $product->id, 'price' => 100]);
            app(StockBook::class)->move($variant->id, Kind::Opening, 2);
            app(StockBook::class)->hold(['sample', 1], [$variant->id => 1]);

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
            SupportLook::query()->create(['hours' => 1]);
            app(Tenant::class)->actAs(null);
            app(TakePayment::class)((int) Order::query()->value('id'), 100, 'cash', null, (string) Str::uuid());
            CustomerNote::query()->create(['customer_id' => Customer::query()->value('id'), 'text' => 'Calls back after five']);

            WooShop::query()->create(['address' => 'https://old.example', 'word_hash' => hash('sha256', Str::random()), 'word_until' => now(), 'back_hash' => hash('sha256', Str::random()), 'back_until' => now(), 'door' => 'd', 'door_hash' => hash('sha256', Str::random()), 'door_secret' => 's']);
            WooGood::query()->create(['address' => 'https://old.example', 'product' => 1, 'kind' => 0, 'name' => 'Cap']);
            WooOrder::query()->create(['address' => 'https://old.example', 'number' => 1, 'shown' => '1', 'there' => 'processing', 'why' => 'goods']);
            $account = CourierAccount::query()->create([
                'courier' => 'steadfast', 'keys' => ['api_key' => 'x', 'secret_key' => 'y'], 'key_end' => 'x',
                'door' => 'd', 'door_hash' => hash('sha256', 'd'), 'door_secret' => 's',
            ]);
            CourierMessage::query()->create(['account_id' => $account->id, 'key' => hash('sha256', 'm')]);
            PayNumber::query()->create(['how' => 'nagad', 'kind' => 'personal', 'number' => '01712000009']);
            PayClaim::query()->create(['order_id' => Order::query()->value('id'), 'once_key' => Str::uuid(), 'how' => 'nagad', 'sent_to' => '01712000009', 'trx' => 'ABC12345', 'asked' => 100])->update(['state' => 'no', 'reason' => 'not_come']);
            DB::table('pay_phone_codes')->insert(['shop_id' => DB::scalar('select current_shop()'), 'user_id' => Member::query()->where('role', 'owner')->value('user_id'), 'code_hash' => $hash = hash('sha256', Str::random()), 'ends_at' => now()->addYear()]);
            DB::select('select join_pay_phone(?, ?, ?)', [$hash, hash('sha256', Str::random()), 'Android']);
            PayText::query()->create(['phone_id' => PayPhone::query()->value('id'), 'how' => 'nagad', 'trx' => 'ABC12345', 'came' => 100, 'sent_at' => now()]);
            DB::table('pay_phone_codes')->insert(['shop_id' => DB::scalar('select current_shop()'), 'user_id' => Member::query()->value('user_id'), 'code_hash' => $hash, 'ends_at' => now()]);
            $pay = PayAccount::query()->create(['how' => 'bkash', 'keys' => ['app_key' => 'x'], 'key_end' => 'x']);
            $try = PayTry::query()->create(['order_id' => Order::query()->value('id'), 'account_id' => $pay->id, 'invoice' => 'P1', 'once_key' => Str::uuid(), 'amount' => 100]);
            $try->update(['state' => 'paying', 'payment_id' => 'x', 'tried_at' => now()]);
            $try->update(['state' => 'paid', 'trx_id' => 'x', 'paid_at' => now()]);
            $bill = Bill::query()->create(['once_key' => Str::uuid(), 'plan' => 'khata', 'months' => 1])->refresh();
            $paid = PayTry::query()->create(['bill_id' => $bill->id, 'invoice' => 'P2', 'once_key' => Str::uuid(), 'amount' => $bill->amount]);
            $paid->update(['state' => 'paying', 'payment_id' => 'y', 'tried_at' => now()]);
            $paid->update(['state' => 'paid', 'trx_id' => 'y', 'paid_at' => now()]);
            DB::select('select settle_bill(?)', [$paid->id]);
            $own = Bill::query()->create(['once_key' => Str::uuid(), 'what' => 'name', 'name' => 'shop'.$bill->shop_id.'.com'])->refresh();
            BoughtName::query()->create(['bill_id' => $own->id, 'holder' => ['name' => 'Labonee Akter']]);
            $top = Bill::query()->create(['once_key' => Str::uuid(), 'what' => 'balance', 'price' => 10000])->refresh();
            $paid = PayTry::query()->create(['bill_id' => $top->id, 'invoice' => 'P3', 'once_key' => Str::uuid(), 'amount' => $top->amount]);
            $paid->update(['state' => 'paying', 'payment_id' => 'z', 'tried_at' => now()]);
            $paid->update(['state' => 'paid', 'trx_id' => 'z', 'paid_at' => now()]);
            DB::select('select settle_bill(?)', [$paid->id]);
            DB::table('plan_warnings')->insert(['shop_id' => $bill->shop_id, 'kind' => 'over', 'about' => '2027-01']);
            PayBack::query()->create(['try_id' => $try->id, 'once_key' => Str::uuid(), 'amount' => 100]);
            Order::query()->update(['state' => 'confirmed']);
            Parcel::query()->create(['order_id' => Order::query()->value('id'), 'account_id' => $account->id, 'courier' => 'steadfast', 'ref' => 'r']);
            MessageText::query()->create(['news' => 'sent', 'text' => 'x']);
            SentMessage::query()->create(['order_id' => Order::query()->value('id'), 'news' => 'confirmed', 'text' => 'x', 'parts' => 1]);
            foreach (['confirmed', 'sent'] as $news) {
                AutoNews::turn((int) DB::scalar('select current_shop()'), News::from($news), true);
            }
            NoMessage::stop('+8801712000008', 'shop');
            AdAccount::query()->create(['place' => 'meta', 'code' => '123456789012345']);
            AdEvent::query()->create(['order_id' => Order::query()->value('id'), 'place' => 'meta', 'wait_confirm' => false]);
            $import = Import::query()->create(['source' => 'site', 'place' => 'https://old.example/', 'state' => 'ready']);
            ImportRow::query()->create(['import_id' => $import->id, 'key' => 'k', 'name' => 'Honey', 'about' => ['description' => null, 'option1_name' => null, 'option2_name' => null, 'kinds' => [], 'photos' => [], 'money' => 'BDT', 'cut' => false]]);
            app(Buy::class)([
                'day' => now()->format('Y-m-d'), 'supplier_id' => Supplier::query()->create(['name' => 'Habib'])->id, 'transport' => 0, 'paid' => 0, 'how' => null, 'bill' => null, 'note' => null,
            ], [Variant::query()->value('id') => ['quantity' => 1, 'amount' => 100]], (string) Str::uuid());
            CostEntry::query()->create(['once_key' => Str::uuid(), 'day' => now()->format('Y-m-d'), 'kind' => 'rent', 'amount' => 100]);
            OrderCost::query()->create(['order_id' => Order::query()->value('id'), 'source' => 'person', 'amount' => 100]);
            Writing::query()->create(['kind' => 'product', 'user_id' => Member::query()->value('user_id')]);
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
            ShopPicture::query()->create(['path' => str_pad((string) app(Tenant::class)->requireShopId(), 32, 'p'), 'width' => 400, 'height' => 300]);
            OwnPage::query()->create(['position' => 0, 'address' => 'about', 'title' => 'About', 'text' => 'x', 'foot' => true]);
            Version::query()->create(['sign' => 'x', 'design' => []]);
            $turn = Turn::query()->create(['user_id' => Member::query()->value('user_id'), 'by_name' => 'Karim', 'way' => 'chat', 'said' => 'x', 'base' => 'x']);
            DB::table('design_offers')->insert(['shop_id' => $turn->shop_id, 'turn_id' => $turn->id, 'kind' => 'show', 'product_id' => Product::query()->value('id'), 'after' => 1]);
            DB::table('design_tools')->insert(['shop_id' => $turn->shop_id, 'sign' => str_repeat('a', 32), 'html' => '<p>x</p>', 'css' => '', 'script' => '']);
            DB::table('design_adds')->insert(['shop_id' => $turn->shop_id, 'turn_id' => $turn->id, 'kind' => 'category', 'name' => 'Shoes']);
            MakerAccount::query()->create(['code' => '12345', 'name' => 'x', 'currency' => 'BDT', 'secret' => 'x', 'key_end' => 'x', 'pages' => []]);
            MadeAd::query()->create(['turn_id' => $turn->id, 'by_name' => 'Karim', 'product_id' => Product::query()->value('id')]);
            $sheet = Sheet::query()->create(['by_name' => 'Karim']);
            SheetCount::query()->create(['sheet_id' => $sheet->id, 'variant_id' => Variant::query()->value('id'), 'hand' => Str::uuid(), 'pieces' => 1]);
            Post::query()->create(['title' => 'We are open', 'text' => 'From nine.', 'for_day' => '2027-01-01', 'live' => true]);
            Booking::query()->create(['title' => 'A table', 'name' => 'Labonee', 'phone' => '+8801812000001', 'for_day' => '2027-01-31']);
            DB::select('select practice_line(0)');
            $call = Call::query()->create(['key' => (string) Str::uuid(), 'way' => 'in', 'phone' => '+8801812000001']);
            CallSound::query()->create(['call_id' => $call->id, 'ref' => 'x']);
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
            Export::query()->create(['user_id' => Member::query()->value('user_id')]);
            DB::table('credit_moves')->insert(['shop_id' => $turn->shop_id, 'kind' => 'start', 'amount' => 10]);
        });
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
}
