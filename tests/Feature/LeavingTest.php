<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Balance\Wallet;
use App\Modules\Domains\Jobs\CloseOutside;
use App\Modules\Domains\Models\Domain;
use App\Modules\Leaving\CloseShop;
use App\Modules\Leaving\Everything;
use App\Modules\Leaving\Gone;
use App\Modules\Leaving\Jobs\ForgetShop;
use App\Modules\Leaving\Jobs\MakeExport;
use App\Modules\Leaving\Jobs\TellOwner;
use App\Modules\Leaving\Models\Export;
use App\Modules\Leaving\PackEverything;
use App\Modules\Messages\Jobs\SendText;
use App\Modules\Messages\Models\SentMessage;
use App\Modules\Messages\OwnerSms;
use App\Modules\Orders\Actions\WriteOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\Models\Customer;
use App\Modules\Orders\Models\CustomerNote;
use App\Modules\Orders\Models\Order;
use App\Modules\Orders\StaffOrder;
use App\Modules\Payments\Http\BuyerPay;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Payments\Taking;
use App\Modules\Returns\PrivatePhotos;
use App\Modules\Shopfront\Clock;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Page;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToWriteFile;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Tests\EveryTable;
use Tests\TestCase;
use ZipArchive;

/** All data in one file, and a shop that goes for good. Runs as the owner of the tables, because only that role can turn the clock back. */
final class LeavingTest extends TestCase
{
    use EveryTable;

    /** @var list<string> */
    protected array $connectionsToTransact = ['owner'];

    private User $owner;

    private Shop $shop;

    private Shop $other;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'owner']);
        Queue::fake();
        foreach (['exports', 'photos', 'private_photos', 'local'] as $disk) {
            Storage::fake($disk);
        }
        $this->owner = $this->person('+8801712000002', 'Karim');
        $this->shop = $this->shop($this->owner, 'karim-store');
        $this->other = $this->shop($this->person('+8801712000003', 'Mina'), 'mina-store');
        // Only the two rows that every shop has: the rest of the sample data can stand once.
        app(Tenant::class)->actAs($this->owner->id);
        $this->fillEveryTable($this->shop);
        app(Tenant::class)->run($this->other, fn () => Customer::query()->create(['phone' => '+8801712000099', 'name' => 'Not of this shop']));
        app(Tenant::class)->enter($this->shop);
        DB::table('return_photos')->update(['name' => 'parcel']);
    }

    /** @return array<string, string> name in the file => what is in it */
    private function packed(): array
    {
        Export::query()->delete();
        $export = Export::query()->create(['user_id' => $this->owner->id]);
        (new MakeExport($this->shop->id, $export->id, 'en'))->handle(app(Tenant::class), app(PackEverything::class));
        app(Tenant::class)->enter($this->shop);
        $export->refresh();
        $this->assertSame('ready', $export->state);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('exports')->path("$export->name.zip")));
        $files = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $files[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        $this->assertCount(1, Storage::disk('exports')->allFiles());

        return $files;
    }

    private function closedFor(int $days): void
    {
        $this->shop->refresh()->update(['status' => 'closed']);
        DB::statement('alter table shops disable trigger close');
        DB::table('shops')->where('id', $this->shop->id)->update(['closed_at' => now()->subDays($days)->subMinute()]);
        DB::statement('alter table shops enable trigger close');
    }

    /** @return array<string, int> */
    private function rows(Shop $shop): array
    {
        $rows = [];
        foreach ($this->shopTables() as $table) {
            $rows[$table] = DB::table($table)->where('shop_id', $shop->id)->count();
        }

        return $rows;
    }

    public function test_the_file_has_every_table_and_nothing_of_another_shop(): void
    {
        Storage::disk('photos')->put('x-1200.webp', 'photo of a shirt');
        Storage::disk('private_photos')->put('parcel.webp', 'photo of a parcel');
        Customer::query()->update(['name' => '=HYPERLINK("http://bad.example")']);
        CustomerNote::query()->update(['text' => 'রঙ লাল']);
        $files = $this->packed();

        foreach ($this->shopTables() as $table) {
            // The head and at least one row.
            $this->assertGreaterThanOrEqual(2, substr_count($files["all/$table.csv"] ?? '', "\r\n"), $table);
        }
        $all = implode("\n", $files);
        $this->assertStringNotContainsString('Not of this shop', $all);
        $this->assertStringNotContainsString('+8801712000099', $all);
        $this->assertSame('photo of a shirt', $files['photos/x.webp']);
        $this->assertSame('photo of a parcel', $files['private-photos/parcel.webp']);
        $this->assertStringContainsString('"\'=HYPERLINK(""http://bad.example"")"', $files['customers.csv']);
        $this->assertStringContainsString('রঙ লাল', $files['all/customer_notes.csv']);
        $this->assertStringContainsString('Returned', $files['orders.csv']);
        $this->assertStringContainsString('1 x Shirt', $files['orders.csv']);
        $this->assertStringContainsString('Shirt', $files['products.csv']);
        $this->assertStringStartsWith("\u{FEFF}Name,", $files['customers.csv']);
        $this->assertStringContainsString('All data of', $files['READ-ME.txt']);
    }

    public function test_no_key_is_in_the_file(): void
    {
        foreach (Everything::tables() as $table) {
            $here = array_map(fn (object $row) => ((array) $row)['name'], DB::select('select column_name as name from information_schema.columns where table_schema = ? and table_name = ?', ['public', $table]));
            foreach (Everything::SECRET[$table] ?? [] as $column) {
                $this->assertContains($column, $here, "$table.$column is not there any more");
            }
            foreach (Everything::columns($table) as $column) {
                // A new column with such a name is either hidden, or it is said here why it need not be.
                $harmless = in_array("$table.$column", ['ad_accounts.key_end', 'calls.key', 'courier_accounts.key_end', 'courier_accounts.keys_at', 'courier_messages.key', 'design_offers.key', 'gone_chats.person_sign', 'import_rows.key', 'maker_accounts.key_end', 'orders.address_key', 'pay_accounts.key_end', 'pay_claims.trx_key', 'pay_texts.trx_key', 'payouts.file_hash', 'spend_accounts.key_end'], true);
                $this->assertTrue($harmless || preg_match('/secret|key(?!word)|token|hash|door|^link$|_sign$/', $column) !== 1 || str_ends_with($column, 'once_key'), "$table.$column looks like a secret");
            }
        }
    }

    public function test_only_the_owner_with_a_second_step_gets_it_once_a_day(): void
    {
        $manager = $this->person('+8801712000005', 'Rina');
        $this->seat($this->shop, $manager, Role::Manager);
        $this->actingAs($manager)->get('/s/karim-store/data')->assertForbidden();
        $this->actingAs($manager)->post('/s/karim-store/data')->assertForbidden();
        Export::query()->delete();

        $this->actingAs($this->owner)->from('/s/karim-store/data')->post('/s/karim-store/data')->assertRedirect('/me/security');
        $this->withKey($this->owner);
        $this->actingAs($this->owner)->post('/s/karim-store/data')->assertRedirect('/prove');
        $this->assertSame(0, Export::query()->count());

        $fresh = ['proved_at' => now()->getTimestamp()];
        $this->withSession($fresh)->post('/s/karim-store/data')->assertSessionHasNoErrors()->assertRedirect('/s/karim-store/data');
        app(Tenant::class)->enter($this->shop);
        $export = Export::query()->sole();
        Queue::assertPushed(MakeExport::class, 1);
        Queue::assertPushed(TellOwner::class, fn (TellOwner $job) => $job->what === 'data_asked');
        $this->withSession($fresh)->post('/s/karim-store/data')->assertSessionHasErrors('file');
        // Not ready yet.
        $this->withSession($fresh)->get("/s/karim-store/data/$export->id")->assertNotFound();

        (new MakeExport($this->shop->id, $export->id, 'bn'))->handle(app(Tenant::class), app(PackEverything::class));
        $this->withSession(['proved_at' => null])->get("/s/karim-store/data/$export->id")->assertRedirect('/prove');
        $this->withSession($fresh)->get("/s/karim-store/data/$export->id")->assertOk()->assertDownload('poshora-karim-store-'.now('Asia/Dhaka')->format('Y-m-d').'.zip');
        $this->assertSame(1, DB::table('audit_entries')->where('action', 'data.taken')->count());

        // Not in another shop, and not after a day.
        $mina = Member::query()->withoutGlobalScopes()->where('shop_id', $this->other->id)->firstOrFail()->user_id;
        $this->withKey($mina = User::query()->findOrFail($mina));
        $this->actingAs($mina)->withSession($fresh)->get("/s/mina-store/data/$export->id")->assertNotFound();
        DB::table('exports')->where('id', $export->id)->update(['ready_at' => now()->subHours(25), 'created_at' => now()->subHours(25)]);
        $this->actingAs($this->owner)->withSession($fresh)->get("/s/karim-store/data/$export->id")->assertNotFound();
        DB::select('select forget_exports()');
        $this->assertSame(['gone', null], [DB::table('exports')->value('state'), DB::table('exports')->value('name')]);
        $this->withSession($fresh)->post('/s/karim-store/data')->assertSessionHasNoErrors();
    }

    public function test_work_that_breaks_leaves_nothing_and_can_be_asked_again(): void
    {
        Export::query()->delete();
        $export = Export::query()->create(['user_id' => $this->owner->id]);
        $job = new MakeExport($this->shop->id, $export->id, 'en');
        $job->failed(null);
        app(Tenant::class)->enter($this->shop);
        $this->assertSame('failed', $export->refresh()->state);
        $this->assertNull(Export::nextAt());
        // Comes late, after it was given up.
        $job->handle(app(Tenant::class), app(PackEverything::class));
        $this->assertSame([], Storage::disk('exports')->allFiles());
    }

    public function test_a_closed_shop_has_one_page_and_can_come_back(): void
    {
        $manager = $this->person('+8801712000005', 'Rina');
        $this->seat($this->shop, $manager, Role::Manager);
        $fresh = ['proved_at' => now()->getTimestamp()];
        $this->actingAs($manager)->withSession($fresh)->post('/s/karim-store/close', ['address' => 'karim-store'])->assertForbidden();
        $this->actingAs($this->owner)->withSession(['proved_at' => null])->post('/s/karim-store/close', ['address' => 'karim-store'])->assertRedirect('/prove');
        $this->withSession($fresh)->post('/s/karim-store/close', ['address' => 'karim'])->assertSessionHasErrors('address');
        $this->get('/s/karim-store/data')->assertInertia(fn (Page $page) => $page->component('leaving/index')->where('days', 30)->has('open.until'));
        $this->assertSame('live', $this->shop->refresh()->status);

        $this->withSession($fresh)->post('/s/karim-store/close', ['address' => ' Karim-Store '])->assertRedirect('/s/karim-store/closed');
        $this->assertSame('closed', $this->shop->refresh()->status);
        Queue::assertPushed(TellOwner::class, fn (TellOwner $job) => $job->what === 'shop_closed');
        foreach (['', '/orders', '/data', '/settings', '/plan'] as $page) {
            $this->get("/s/karim-store$page")->assertRedirect('/s/karim-store/closed');
        }
        $this->post('/s/karim-store/open')->assertStatus(303)->assertRedirect('/s/karim-store/closed');
        $this->assertSame('closed', $this->shop->refresh()->status);
        $this->get('/s/karim-store/closed')->assertInertia(fn (Page $page) => $page->component('leaving/closed')->where('owner', true)->has('bills', 2)->has('file'));
        $this->actingAs($manager)->get('/s/karim-store/closed')->assertInertia(fn (Page $page) => $page->where('owner', false)->where('file', null)->where('bills', []));
        $this->actingAs($manager)->post('/s/karim-store/reopen')->assertForbidden();
        $this->get('http://karim-store.poshora.test/')->assertNotFound();

        // A deletion that broke off in its last moment had put the shop on the list. Back again, it must not stay there.
        Gone::add($this->shop);
        $this->assertCount(1, Storage::disk('local')->files('gone'));
        $this->actingAs($this->owner)->post('http://'.parse_url((string) config('app.url'), PHP_URL_HOST).'/s/karim-store/reopen')->assertRedirect();
        $this->assertSame([], Storage::disk('local')->files('gone'));
        $shop = $this->shop->refresh();
        $this->assertSame(['paused', null], [$shop->status, $shop->closed_at]);
        $this->assertSame(2, DB::table('audit_entries')->where('shop_id', $shop->id)->whereIn('action', ['shop.closed', 'shop.came_back'])->count());
    }

    public function test_whoever_ordered_still_sees_the_order_of_a_closed_shop(): void
    {
        $host = 'http://karim-store.poshora.test';
        $order = Order::query()->orderBy('id')->firstOrFail();
        ShopFront::mine()->update(['return_days' => 7, 'phone' => '+8801712000002', 'show_phone' => true]);
        $this->closedFor(10);
        $last = Clock::day(now()->addDays(20)->subMinute());
        $page = $this->get("$host/o/$order->token", ['Cookie' => 'lang=en'])->assertOk()->assertSee('id="closed"', false)->assertSee(__('shopfront.track.closed', locale: 'bn')[0]);
        $page->assertSee(__('shopfront.track.closed', locale: 'bn')[2])->assertDontSee(__('shopfront.track.pay', locale: 'bn'));
        $this->assertStringNotContainsString('href="/', (string) $page->getContent());
        $this->assertStringNotContainsString('/sms"', (string) $page->getContent());
        $this->assertStringNotContainsString("/o/$order->token/", (string) $page->getContent());
        $this->assertStringContainsString('noindex', (string) $page->getContent());
        DB::table('parcels')->where('order_id', $order->id)->exists() ?: $page->assertDontSee(__("shopfront.track.after.{$order->state->value}.0", locale: 'bn'));
        $this->assertStringContainsString((string) now()->addDays(20)->subMinute()->setTimezone('Asia/Dhaka')->day, $last);

        foreach (['/', '/products', '/basket', '/checkout', "/o/$order->token/return", '/preview', '/robots.txt', '/thanks'] as $gone) {
            $this->get($host.$gone)->assertNotFound();
        }
        foreach (["/o/$order->token/pay", "/o/$order->token/sms", "/o/$order->token/return", '/basket', '/checkout'] as $gone) {
            $this->post($host.$gone)->assertNotFound();
        }
        $this->post("$host/language", ['language' => 'en', 'back' => "/o/$order->token"])->assertRedirect("$host/o/$order->token");
        $this->get("$host/o/".str_repeat('0', 32))->assertNotFound();
    }

    public function test_the_sheets_of_a_killed_worker_do_not_stay(): void
    {
        $disk = Storage::fake('exports');
        $disk->put('old.zip.work/orders.csv', 'x');
        $disk->put('new.zip.work/orders.csv', 'x');
        touch($disk->path('old.zip.work'), now()->subMinutes(31)->getTimestamp());
        touch($disk->path('new.zip.work'), now()->subMinutes(5)->getTimestamp());
        Artisan::call('schedule:test', ['--name' => 'forget-exports']);
        $this->assertSame(['new.zip.work'], $disk->directories());
    }

    public function test_a_shop_that_is_being_deleted_packs_nothing(): void
    {
        $this->withKey($this->owner);
        Export::query()->delete();
        $gone = false;
        // After the door has let the owner in, and before the wish is written down.
        DB::listen(function (QueryExecuted $query) use (&$gone): void {
            if (! $gone && str_contains($query->sql, 'from "shop_members"')) {
                $gone = true;
                DB::table('shops')->where('id', $this->shop->id)->update(['status' => 'closed']);
                DB::table('shops')->where('id', $this->shop->id)->update(['forgotten_at' => now()]);
            }
        });
        $this->actingAs($this->owner)->withSession(['proved_at' => now()->getTimestamp()])->post('/s/karim-store/data')->assertNotFound();
        $this->assertSame([true, 0], [$gone, DB::table('exports')->count()]);
    }

    public function test_a_buyer_who_comes_back_from_paying_loses_no_money_to_a_closed_shop(): void
    {
        app(Tenant::class)->enter($this->shop);
        $order = Order::query()->where('state', 'new')->first() ?? Order::query()->orderBy('id')->firstOrFail();
        $this->closedFor(1);
        app(Tenant::class)->enter($this->shop);
        $this->assertSame('closed', Taking::not($order, 1000));
        $this->assertSame([], BuyerPay::sums($order));
    }

    public function test_no_message_goes_out_of_a_closed_shop(): void
    {
        $order = Order::query()->orderBy('id')->firstOrFail();
        SentMessage::query()->delete();
        $message = SentMessage::query()->create(['order_id' => $order->id, 'news' => 'confirmed', 'text' => 'x', 'parts' => 1])->refresh();
        $this->closedFor(1);
        (new SendText($this->shop->id, $message->id))->handle(app(Tenant::class), $this->sms);
        app(Tenant::class)->enter($this->shop);
        $this->assertSame(['stopped', []], [$message->refresh()->state, $this->sms->sent]);
    }

    public function test_a_deleted_shop_is_not_there_any_more(): void
    {
        Storage::disk('exports')->put('old.zip', 'x');
        Export::query()->delete();
        $export = Export::query()->create(['user_id' => $this->owner->id]);
        DB::table('exports')->where('id', $export->id)->update(['name' => 'old', 'state' => 'ready']);
        $before = $this->shop->refresh();
        $this->closedFor(31);
        (new ForgetShop($this->shop->id))->handle(app(Tenant::class));
        $this->assertNotNull($this->shop->refresh()->forgotten_at);
        $this->assertSame([], Storage::disk('exports')->allFiles());
        // A page that was open all the time, and one that asks by its address.
        foreach (['close', 'reopen'] as $what) {
            try {
                app(CloseShop::class)->{$what}($before);
                $this->fail("A deleted shop did $what.");
            } catch (NotFoundHttpException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->actingAs($this->owner)->get('/s/karim-store')->assertNotFound();
        $this->get('http://karim-store.poshora.test/')->assertNotFound();
        $this->assertNull((new Shop)->resolveRouteBinding('karim-store'));
    }

    public function test_every_picture_that_would_be_deleted_is_in_the_file(): void
    {
        $places = ['line', 'version', 'section', 'turn', 'draft', 'logo', 'news', str_repeat('k', 32)];
        foreach ($places as $name) {
            Storage::disk('photos')->put("$name-1200.webp", $name);
        }
        // The picture of the day of the order. The product shows another one since.
        $photo = DB::table('product_photos')->where('shop_id', $this->shop->id)->orderBy('id')->first() ?? $this->fail('No photo.');
        $size = DB::table('variants')->where('product_id', $photo->product_id)->orderBy('id')->first() ?? $this->fail('No size.');
        DB::table('product_photos')->where('id', $photo->id)->update(['path' => 'line']);
        app(WriteOrder::class)->take(new StaffOrder(new Buyer('Labonee', '+8801819336200', 'House 14', 'dhaka'), Basket::of([$size->id => 1]), 0, 0, $size->price), 'hand', (string) Str::uuid());
        DB::table('product_photos')->where('id', $photo->id)->update(['path' => $photo->path]);
        $this->assertSame(1, DB::table('order_lines')->where('photo', 'line')->count());
        DB::table('design_versions')->where('shop_id', $this->shop->id)->update(['design' => json_encode(['photo' => ['path' => 'version'], 'sections' => [['photo' => ['path' => 'section']]]])]);
        DB::table('design_turns')->where('shop_id', $this->shop->id)->update(['photo' => json_encode(['path' => 'turn']), 'draft' => json_encode(['photo' => ['path' => 'draft'], 'sections' => []])]);
        DB::table('shop_pictures')->insert(['shop_id' => $this->shop->id, 'path' => $places[7], 'width' => 10, 'height' => 10]);
        DB::table('posts')->insert(['shop_id' => $this->shop->id, 'title' => 'Holiday', 'text' => 'Closed.', 'for_day' => '2027-01-01', 'photo' => 'news', 'photo_width' => 1, 'photo_height' => 1]);
        $files = $this->packed();
        foreach (array_diff($places, ['logo']) as $name) {
            $this->assertContains($name, $files);
        }
    }

    public function test_a_cell_runs_nothing_in_excel(): void
    {
        foreach (['=1+1', ' =1', "\u{00A0}=1", "\u{200B}=1", "\u{FEFF}+1a", "\u{FF1D}1", "\t1", "\r=1", '@x', '-2+3', "\u{2009}\u{200D}-x"] as $bad) {
            $this->assertSame("'$bad", Everything::harmless($bad));
        }
        foreach (['', 'Karim', '-20.50', '+8801712000002', '100', 'a=b', "\u{00A0}Karim", 'রঙ লাল'] as $good) {
            $this->assertSame($good, Everything::harmless($good));
        }
    }

    public function test_nothing_goes_before_its_time(): void
    {
        $forget = function (): void {
            (new ForgetShop($this->shop->id))->handle(app(Tenant::class));
            app(Tenant::class)->enter($this->shop);
        };
        $before = $this->rows($this->shop);
        $forget();
        $this->closedFor(29);
        $forget();
        $this->assertSame($before, $this->rows($this->shop));
        // A payment that bKash has not settled is waited for.
        $this->closedFor(31);
        $try = PayTry::query()->whereNotNull('order_id')->firstOrFail();
        DB::statement('alter table pay_tries disable trigger user');
        DB::table('pay_tries')->where('id', $try->id)->update(['state' => 'unsure', 'trx_id' => null, 'paid_at' => null]);
        DB::statement('alter table pay_tries enable trigger user');
        $forget();
        $this->assertSame($before, $this->rows($this->shop));
        // An old backup still has the shop, so nothing goes before it stands on the list that a restore reads.
        $this->closedFor(91);
        Storage::fake('local')->put('gone', 'a file where the folder should be');
        try {
            $forget();
            $this->fail('deleted without a line on the list');
        } catch (RuntimeException|UnableToCreateDirectory|UnableToWriteFile) {
            app(Tenant::class)->enter($this->shop);
        }
        $this->assertSame($before, $this->rows($this->shop));
        $born = Shop::query()->findOrFail($this->shop->id)->created_at?->getTimestamp();
        Storage::fake('local');
        $forget();
        $this->assertSame(0, $this->rows($this->shop)['orders']);
        $this->assertSame(["gone/{$this->shop->id}-$born"], Storage::disk('local')->files('gone'));
    }

    public function test_after_thirty_days_everything_goes_but_our_bills(): void
    {
        foreach (['x-1200.webp', 'x-320.webp', 'keep-1200.webp'] as $file) {
            Storage::disk('photos')->put($file, 'x');
        }
        Storage::disk('private_photos')->put('parcel.webp', 'x');
        Domain::query()->update(['went_outside' => true, 'outside_id' => 'abc']);
        DB::table('pay_backs')->update(['next_ask_at' => null]);
        $owner = DB::table('shop_members')->where('shop_id', $this->shop->id)->where('role', 'owner')->value('user_id');
        $this->assertTrue(DB::table('start_given')->where('user_id', $owner)->exists());
        $neighbour = $this->rows($this->other);
        $people = DB::table('users')->count();
        $this->closedFor(31);
        app(Tenant::class)->run($this->shop, fn () => DB::table('audit_entries')->insert(['shop_id' => $this->shop->id, 'action' => 'shop.closed']));

        $this->assertSame([$this->shop->id], array_map(fn (object $row) => ((array) $row)['id'], DB::select('select shops_to_forget() as id')));
        (new ForgetShop($this->shop->id))->handle(app(Tenant::class));
        // What waits for the end of a transaction is asked now.
        DB::statement('set constraints all immediate');

        $left = array_filter($this->rows($this->shop));
        ksort($left);
        $this->assertSame(['audit_entries' => 1, 'bills' => 3, 'pay_tries' => 2], $left);
        $this->assertSame($neighbour, $this->rows($this->other));
        $this->assertSame($people, DB::table('users')->count());
        // A new shop of the same person gets no second money to try.
        $again = $this->shop(User::query()->whereKey($owner)->firstOrFail(), 'rongdhonu-again');
        $this->assertSame(0, app(Tenant::class)->run($again, fn () => Wallet::left()));
        $shop = $this->shop->refresh();
        $this->assertSame(['-', 'karim-store', 'closed'], [$shop->name, $shop->slug, $shop->status]);
        Queue::assertPushed(CloseOutside::class, fn (CloseOutside $job) => $job->outsideId === 'abc' && $job->host === 'www.karim.com');

        app(PrivatePhotos::class)->dropLost();
        $this->assertSame([['keep-1200.webp'], []], [Storage::disk('photos')->allFiles(), Storage::disk('private_photos')->allFiles()]);
        $this->assertSame(0, DB::table('lost_photos')->count());

        // It is gone for its people, stays gone, and its address stays taken.
        $this->actingAs($this->owner)->get('/s/karim-store')->assertNotFound();
        $this->assertSame([], DB::select('select shops_to_forget()'));
        $this->expectException(QueryException::class);
        $shop->update(['status' => 'paused']);
    }

    public function test_a_picture_of_another_shop_stays_whatever_was_typed(): void
    {
        [$typed, $held, $own] = [str_repeat('a', 32), str_repeat('b', 32), str_repeat('c', 32)];
        foreach ([$typed, $held, $own] as $name) {
            Storage::disk('photos')->put("$name-1200.webp", 'x');
        }
        $photo = fn (string $name): array => ['path' => $name, 'width' => 10, 'height' => 10];
        // Its name stands in the address of every picture, so anybody can type it as a title.
        $sections = json_encode([['id' => 'x', 'kind' => 'text', 'title' => $typed, 'text' => "\"$typed\""], ['id' => 'y', 'kind' => 'picture', 'photo' => $photo($held), 'text' => ''], ['id' => 'z', 'kind' => 'picture', 'photo' => $photo($own), 'text' => '']], JSON_THROW_ON_ERROR);
        DB::table('shop_fronts')->updateOrInsert(['shop_id' => $this->shop->id], ['sections' => $sections]);
        app(Tenant::class)->run($this->other, fn () => DB::table('shop_fronts')->updateOrInsert(['shop_id' => $this->other->id], ['sections' => json_encode([['id' => 'q', 'kind' => 'picture', 'photo' => $photo($held), 'text' => '']], JSON_THROW_ON_ERROR)]));
        $this->assertArrayHasKey("photos/$own.webp", $this->packed());

        DB::table('pay_backs')->update(['next_ask_at' => null]);
        $this->closedFor(31);
        (new ForgetShop($this->shop->id))->handle(app(Tenant::class));
        $names = DB::table('lost_photos')->pluck('name');
        $this->assertContains($own, $names);
        $this->assertNotContains($typed, $names);
        $this->assertNotContains($held, $names);
        app(PrivatePhotos::class)->dropLost();
        Storage::disk('photos')->assertExists(["$typed-1200.webp", "$held-1200.webp"]);
        Storage::disk('photos')->assertMissing("$own-1200.webp");
    }

    public function test_the_owner_is_reminded_once(): void
    {
        $tell = function (): void {
            foreach (DB::select('select shops_to_remind() as id') as $row) {
                (new TellOwner(((array) $row)['id'], 'shop_closing'))->handle(app(Tenant::class), app(OwnerSms::class));
            }
            app(Tenant::class)->enter($this->shop);
        };
        $this->closedFor(20);
        $tell();
        $this->assertCount(0, $this->sms->sent);
        $this->closedFor(24);
        $tell();
        $tell();
        $this->assertCount(1, $this->sms->sent);
        (new TellOwner($this->shop->id, 'data_asked'))->handle(app(Tenant::class), app(OwnerSms::class));
        $this->assertCount(2, $this->sms->sent);
        $this->assertStringNotContainsString('sms.', json_encode($this->sms->sent, JSON_THROW_ON_ERROR));
    }

    public function test_the_website_cannot_forget_a_shop_by_itself(): void
    {
        config(['database.default' => 'pgsql']);
        DB::beginTransaction();
        try {
            $this->assertFalse(DB::scalar('select forget_shop(1)'));
            $this->assertFalse(DB::scalar("select has_column_privilege('poshora_app', 'exports', 'user_id', 'UPDATE')"));
            $this->assertFalse(DB::scalar("select has_table_privilege('poshora_app', 'exports', 'DELETE')"));
        } finally {
            DB::rollBack();
        }
    }
}
