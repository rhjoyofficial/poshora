<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Domains\Jobs\CloseOutside;
use App\Modules\Domains\Models\Domain;
use App\Modules\Leaving\Everything;
use App\Modules\Leaving\Jobs\ForgetShop;
use App\Modules\Leaving\Jobs\MakeExport;
use App\Modules\Leaving\Jobs\TellOwner;
use App\Modules\Leaving\Models\Export;
use App\Modules\Leaving\PackEverything;
use App\Modules\Orders\Models\Customer;
use App\Modules\Orders\Models\CustomerNote;
use App\Modules\Payments\Models\PayTry;
use App\Modules\Returns\PrivatePhotos;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Page;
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
        foreach (['exports', 'photos', 'private_photos'] as $disk) {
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
                $harmless = in_array("$table.$column", ['ad_accounts.key_end', 'courier_accounts.key_end', 'courier_accounts.keys_at', 'courier_messages.key', 'design_offers.key', 'gone_chats.person_sign', 'import_rows.key', 'orders.address_key', 'pay_accounts.key_end', 'payouts.file_hash', 'spend_accounts.key_end'], true);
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
        $this->get('/s/karim-store/closed')->assertInertia(fn (Page $page) => $page->component('leaving/closed')->where('owner', true)->has('bills', 1)->has('file'));
        $this->actingAs($manager)->get('/s/karim-store/closed')->assertInertia(fn (Page $page) => $page->where('owner', false)->where('file', null)->where('bills', []));
        $this->actingAs($manager)->post('/s/karim-store/reopen')->assertForbidden();
        $this->get('http://karim-store.poshora.test/')->assertNotFound();

        $this->actingAs($this->owner)->post('http://'.parse_url((string) config('app.url'), PHP_URL_HOST).'/s/karim-store/reopen')->assertRedirect();
        $shop = $this->shop->refresh();
        $this->assertSame(['paused', null], [$shop->status, $shop->closed_at]);
        $this->assertSame(2, DB::table('audit_entries')->where('shop_id', $shop->id)->whereIn('action', ['shop.closed', 'shop.came_back'])->count());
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
        $this->closedFor(91);
        $forget();
        $this->assertSame(0, $this->rows($this->shop)['orders']);
    }

    public function test_after_thirty_days_everything_goes_but_our_bills(): void
    {
        foreach (['x-1200.webp', 'x-320.webp', 'keep-1200.webp'] as $file) {
            Storage::disk('photos')->put($file, 'x');
        }
        Storage::disk('private_photos')->put('parcel.webp', 'x');
        Domain::query()->update(['went_outside' => true, 'outside_id' => 'abc']);
        DB::table('pay_backs')->update(['next_ask_at' => null]);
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
        $this->assertSame(['audit_entries' => 1, 'bills' => 1, 'pay_tries' => 1], $left);
        $this->assertSame($neighbour, $this->rows($this->other));
        $this->assertSame($people, DB::table('users')->count());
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
                (new TellOwner(((array) $row)['id'], 'shop_closing'))->handle(app(Tenant::class), $this->sms);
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
        (new TellOwner($this->shop->id, 'data_asked'))->handle(app(Tenant::class), $this->sms);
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
