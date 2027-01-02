<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Catalogue\PhotoStore;
use App\Modules\Import\Actions\BringRow;
use App\Modules\Import\Actions\KeepRows;
use App\Modules\Import\Found;
use App\Modules\Import\Jobs\BringRows;
use App\Modules\Import\Jobs\ReadSite;
use App\Modules\Import\Models\Import;
use App\Modules\Import\Models\ImportRow;
use App\Modules\Import\Sources\ProductPages;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Member;
use App\Modules\Shops\Models\Shop;
use App\Support\SiteFailed;
use App\Support\StrangerSite;
use App\Support\Tenancy\Tenant;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Page;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class ImportTest extends TestCase
{
    private User $owner;

    private Shop $mine;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('photos');
        Queue::fake();
        $this->app->bind(StrangerSite::class, fn () => new StrangerSite(fn (string $host) => str_contains($host, 'inside') ? ['10.0.0.5'] : ['93.184.215.14'], 0));
        $this->owner = $this->person();
        $this->mine = $this->shop($this->owner);
        $this->actingAs($this->owner);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    private function inShop(callable $work, ?Shop $shop = null): mixed
    {
        return app(Tenant::class)->run($shop ?? $this->mine, $work);
    }

    private static function photo(): string
    {
        ob_start();
        imagejpeg(imagecreatetruecolor(40, 50));

        return (string) ob_get_clean();
    }

    /** @param array<string, mixed> $product */
    private static function page(array $product, string $more = ''): string
    {
        return '<html><head><script type="application/ld+json">'.json_encode(['@context' => 'https://schema.org', '@type' => 'Product'] + $product).'</script>'.$more.'</head><body><h1>x</h1></body></html>';
    }

    /** @param array<string, string> $pages path => page */
    private function site(array $pages): void
    {
        $map = '<urlset>'.implode('', array_map(fn (string $path) => "<url><loc>https://old.example$path</loc></url>", array_keys($pages))).'</urlset>';
        Http::swap(new Factory);
        Http::fake([
            'old.example/sitemap.xml' => Http::response($map, 200, ['Content-Type' => 'application/xml']),
            ...array_combine(array_map(fn (string $path) => "old.example$path", array_keys($pages)), array_map(fn (string $page) => Http::response($page, 200, ['Content-Type' => 'text/html']), $pages)),
            'cdn.example/*' => Http::response(self::photo(), 200, ['Content-Type' => 'image/jpeg']),
            '*' => Http::response('no', 404),
        ]);
    }

    private function start(string $address = 'old.example'): Import
    {
        $this->post("/s/{$this->mine->slug}/products/import", ['address' => $address, 'mine' => true])->assertSessionHasNoErrors()->assertRedirect("/s/{$this->mine->slug}/products/import");
        app()->call([new ReadSite($this->mine->id, $this->import()->id), 'handle']);

        return $this->import();
    }

    private function import(): Import
    {
        return $this->inShop(fn () => Import::query()->latest('id')->firstOrFail());
    }

    private function row(string $name): ImportRow
    {
        return $this->inShop(fn () => ImportRow::query()->where('name', $name)->latest('id')->firstOrFail());
    }

    private function bring(bool $live = false): void
    {
        $this->post("/s/{$this->mine->slug}/products/import/bring", ['live' => $live])->assertSessionHasNoErrors();
        $seat = $this->inShop(fn () => Member::query()->firstOrFail());
        app()->call([new BringRows($this->mine->id, $this->import()->id, $seat->id), 'handle']);
    }

    /** @return array<string, mixed> */
    private static function offer(int|float|string $price, string $stock = 'InStock', string $money = 'BDT'): array
    {
        return ['@type' => 'Offer', 'price' => $price, 'priceCurrency' => $money, 'availability' => "https://schema.org/$stock"];
    }

    public function test_what_was_sold_out_there_is_sold_out_here_and_the_rest_must_be_counted(): void
    {
        $this->site([
            '/product/chia' => self::page(['name' => 'Chia Seeds 500gm', 'sku' => 'CHI', 'image' => 'https://cdn.example/1.jpg', 'description' => '<p>Good &amp; clean</p><script>x()</script>', 'offers' => self::offer('690.00', 'OutOfStock')]),
            '/product/honey' => self::page(['name' => 'Honey', 'image' => ['https://cdn.example/2.jpg', 'https://inside.example/3.jpg'], 'offers' => self::offer(990)]),
            '/product/salt' => self::page(['name' => 'Salt', 'offers' => ['price' => '1,250.50', 'priceCurrency' => 'BDT']]),
            '/product/tea' => self::page(['name' => 'Tea', 'offers' => self::offer(100, 'PreOrder')]),
            '/about' => self::page(['name' => 'Not a product page', 'offers' => self::offer(1)]),
        ]);
        $import = $this->start();
        $this->assertSame(['ready', null], [$import->state, $import->why]);
        $this->assertSame(0, $this->inShop(fn () => Product::query()->count()));

        $this->bring(live: true);
        $this->assertSame('done', $this->import()->state);
        $made = $this->inShop(fn () => Product::query()->with('variants.level', 'photos')->orderBy('id')->get());
        $this->assertSame([
            ['Chia Seeds 500gm', 'live', 69000, 0, true, 1], ['Honey', 'live', 99000, 0, false, 1], ['Salt', 'live', 125050, 0, false, 0], ['Tea', 'live', 10000, 0, true, 0],
        ], $made->map(fn (Product $p) => [$p->name, $p->status, $p->variants[0]->price, $p->variants[0]->level->on_hand, $p->variants[0]->level->counted, $p->photos->count()])->all());
        $this->assertSame('Good & clean', $made[0]->description);
        $this->assertSame(1, $this->row('Honey')->photos_missed);

        // None of them can be bought before somebody has counted.
        $this->assertFalse($made->contains(fn (Product $p) => $p->variants[0]->level->on_hand > 0 || $p->variants[0]->sell_without_stock));
        $this->get("/s/{$this->mine->slug}/products/import?tab=here")->assertInertia(fn (Page $page) => $page->where('counts.here', 4)->where('import.missed', 1)->has('rows', 4));
    }

    public function test_a_question_stands_in_the_way_until_the_seller_answers(): void
    {
        $this->inShop(fn () => Variant::query()->create(['product_id' => Product::query()->create(['name' => 'Honey'])->id, 'price' => 100, 'sku' => 'HON-1']));
        $this->site([
            '/product/1' => self::page(['name' => 'honey', 'offers' => self::offer(990)]),
            '/product/2' => self::page(['name' => 'Other honey', 'sku' => 'hon-1', 'offers' => self::offer(990)]),
            '/product/3' => self::page(['name' => 'Foreign', 'offers' => self::offer(12, 'InStock', 'USD')]),
            '/product/4' => self::page(['name' => 'No price', 'offers' => self::offer(0)]),
            '/product/5' => self::page(['name' => 'Two prices', 'offers' => [self::offer(100), self::offer(200)]]),
            '/product/6' => self::page(['name' => 'From', 'offers' => ['@type' => 'AggregateOffer', 'lowPrice' => 5, 'highPrice' => 9, 'priceCurrency' => 'BDT']]),
            '/product/7' => self::page(['name' => 'Fine', 'offers' => self::offer(50)]),
        ]);
        $this->start();
        $this->assertSame(['twice', 'twice', 'price', 'price', 'price', 'price', null], $this->inShop(fn () => ImportRow::query()->orderBy('id')->pluck('ask')->all()));
        $this->bring();
        $this->assertSame(['Honey', 'Fine'], $this->inShop(fn () => Product::query()->orderBy('id')->pluck('name')->all()));
        $this->assertSame('ready', $this->import()->state);

        $base = "/s/{$this->mine->slug}/products/import/rows";
        $this->post("$base/{$this->row('Foreign')->id}", ['kinds' => [['price' => '0', 'offer' => '', 'stock' => 'x']]])->assertSessionHasErrors(['kinds.0.price', 'kinds.0.stock']);
        $this->post("$base/{$this->row('Foreign')->id}", ['kinds' => [['price' => '1,400', 'offer' => '1500', 'stock' => '']]])->assertSessionHasErrors(['kinds.0.offer']);
        $this->post("$base/{$this->row('Foreign')->id}", ['kinds' => []])->assertSessionHasErrors('row');
        $this->post("$base/{$this->row('Foreign')->id}", ['kinds' => [['price' => '১,৪০০', 'offer' => '1300', 'stock' => '7']]])->assertSessionHasNoErrors();
        $this->post("$base/{$this->row('Other honey')->id}", ['twin_ok' => true, 'skip' => false])->assertSessionHasNoErrors();
        $this->bring();

        $foreign = $this->inShop(fn () => Product::query()->with('variants.level')->where('name', 'Foreign')->firstOrFail()->variants[0]);
        $this->assertSame([140000, 130000, 7, true], [$foreign->price, $foreign->offer_price, $foreign->level->on_hand, $foreign->level->counted]);
        // The code stays with the product that had it first.
        $this->assertSame([null, 'HON-1'], $this->inShop(fn () => [Product::query()->with('variants')->where('name', 'Other honey')->firstOrFail()->variants[0]->sku, Variant::query()->orderBy('id')->value('sku')]));
        $this->post("$base/{$this->row('Foreign')->id}", ['name' => 'Again'])->assertSessionHasErrors('row');
    }

    public function test_a_row_becomes_one_product_however_often_it_is_asked_for(): void
    {
        $this->site(['/product/1' => self::page(['name' => 'Honey', 'offers' => self::offer(990)])]);
        $import = $this->start();
        $seat = $this->inShop(fn () => Member::query()->firstOrFail());
        $this->post("/s/{$this->mine->slug}/products/import/bring", ['live' => false]);
        $this->post("/s/{$this->mine->slug}/products/import/bring", ['live' => false])->assertSessionHasErrors('row');
        Queue::assertPushed(BringRows::class, 1);

        foreach ([1, 2] as $ignored) {
            app(Tenant::class)->runFor($this->mine, $seat, fn () => app(BringRow::class)($import, $this->row('Honey')->id, $seat));
            app()->call([new BringRows($this->mine->id, $import->id, $seat->id), 'handle']);
        }
        $this->assertSame(1, $this->inShop(fn () => Product::query()->count()));

        // And the database says so too.
        $this->expectException(QueryException::class);
        $this->inShop(fn () => ImportRow::query()->update(['state' => 'waiting', 'product_id' => null]));
    }

    public function test_it_belongs_to_one_shop_and_to_people_who_may_change_products(): void
    {
        $this->site(['/product/1' => self::page(['name' => 'Honey', 'offers' => self::offer(990)])]);
        $import = $this->start();
        $row = $this->row('Honey')->id;

        $packer = $this->person('+8801712000005', 'Packer');
        $this->seat($this->mine, $packer, Role::Packer);
        $stranger = $this->person('+8801712000006', 'Stranger');
        $other = $this->shop($stranger, 'other-shop');
        foreach ([[$packer, $this->mine, 403], [$stranger, $this->mine, 404]] as [$who, $shop, $status]) {
            $this->actingAs($who);
            $base = "/s/$shop->slug/products/import";
            foreach ([$this->get($base), $this->get("$base/sheet"), $this->post($base, ['address' => 'old.example', 'mine' => true]), $this->post("$base/rows/$row", ['skip' => true]), $this->post("$base/bring", ['live' => true]), $this->delete($base)] as $answer) {
                $this->assertSame($status, $answer->status());
            }
        }
        $this->actingAs($stranger);
        $this->post('/s/other-shop/products/import', ['address' => 'old.example', 'mine' => true]);
        $this->inShop(fn () => Import::query()->update(['state' => 'ready']), $other);
        $this->post("/s/other-shop/products/import/rows/$row", ['skip' => true])->assertNotFound();
        // A job with a wrong shop finds nothing.
        app()->call([new BringRows($other->id, $import->id, 1), 'handle']);
        $this->assertFalse($this->row('Honey')->skip);

        // Somebody who lost the right between the press and the work.
        $manager = $this->person('+8801712000007', 'Manager');
        $seat = $this->seat($this->mine, $manager, Role::Manager);
        $this->actingAs($manager)->post("/s/{$this->mine->slug}/products/import/bring", ['live' => false])->assertSessionHasNoErrors();
        $this->inShop(fn () => $seat->update(['role' => Role::Packer]));
        app()->call([new BringRows($this->mine->id, $import->id, $seat->id), 'handle']);
        $this->assertSame([0, 'ready', 'stopped'], [$this->inShop(fn () => Product::query()->count()), $this->import()->state, $this->import()->why]);
    }

    public function test_the_change_log_names_the_person_although_a_worker_did_it(): void
    {
        $this->site(['/product/1' => self::page(['name' => 'Honey', 'offers' => self::offer(990, 'OutOfStock')])]);
        $this->start();
        $this->app['auth']->forgetGuards();
        $seat = $this->inShop(fn () => Member::query()->firstOrFail());
        $this->inShop(fn () => Import::query()->update(['state' => 'bringing']));
        app()->call([new BringRows($this->mine->id, $this->import()->id, $seat->id), 'handle']);

        $this->inShop(function (): void {
            $this->assertSame('Sabrina', DB::table('audit_entries')->where('action', 'product.added')->value('by_name'));
            $this->assertSame($this->owner->id, DB::table('stock_moves')->value('user_id'));
        });
        $this->assertNull(app(Tenant::class)->seat());
        $this->assertSame('', DB::selectOne("select current_setting('app.user_id') as who")->who);
    }

    public function test_an_address_that_cannot_be_read_says_why(): void
    {
        $post = fn (array $typed) => $this->post("/s/{$this->mine->slug}/products/import", $typed);
        $post(['address' => 'old.example'])->assertSessionHasErrors('mine');
        $post(['mine' => true])->assertSessionHasErrors('address');
        foreach (['http://127.0.0.1/', 'file:///etc/passwd', 'old', 'http://old.example:8080'] as $wrong) {
            $post(['address' => $wrong, 'mine' => true])->assertSessionHasErrors('address');
        }
        $this->assertSame(0, $this->inShop(fn () => Import::query()->count()));

        Http::fake(['shut.example/robots.txt' => Http::response("User-agent: *\nDisallow: /"), 'quiet.example/*' => Http::failedConnection(), '*' => Http::response('<html>hello</html>')]);
        foreach (['inside.example' => 'address', 'shut.example' => 'unwelcome', 'quiet.example' => 'silent', 'empty.example' => 'nothing'] as $address => $why) {
            $import = $this->start($address);
            $this->assertSame(['failed', $why], [$import->state, $import->why], $address);
        }
        // The fifth of the day still goes, the sixth does not.
        $this->start('empty.example');
        $post(['address' => 'empty.example', 'mine' => true])->assertSessionHasErrors('start');
    }

    public function test_one_runs_at_a_time_and_can_be_dropped(): void
    {
        $this->site(['/product/1' => self::page(['name' => 'Honey', 'offers' => self::offer(990)]), '/product/2' => self::page(['name' => 'Salt', 'offers' => self::offer(0)])]);
        $this->start();
        $this->post("/s/{$this->mine->slug}/products/import", ['address' => 'old.example', 'mine' => true])->assertSessionHasErrors('start');
        $this->bring();
        $this->delete("/s/{$this->mine->slug}/products/import")->assertRedirect();
        $this->assertSame(['left', 1, 1], [$this->import()->state, $this->inShop(fn () => ImportRow::query()->count()), $this->inShop(fn () => Product::query()->count())]);
        $this->get("/s/{$this->mine->slug}/products/import")->assertInertia(fn (Page $page) => $page->where('import', null));
        $this->start();

        // Dropped while it was being read: nothing more is written.
        $this->inShop(fn () => Import::query()->latest('id')->first()?->update(['state' => 'reading']));
        $import = $this->import();
        $this->delete("/s/{$this->mine->slug}/products/import");
        app()->call([new ReadSite($this->mine->id, $import->id), 'handle']);
        $this->assertSame('left', $this->import()->state);
        $this->assertSame(0, $this->inShop(fn () => ImportRow::query()->where('import_id', $import->id)->count()));
    }

    public function test_a_worker_that_died_does_not_block_the_shop(): void
    {
        $this->site(['/product/1' => self::page(['name' => 'Honey', 'offers' => self::offer(990)])]);
        $this->start();
        foreach (['bringing' => 'ready', 'reading' => 'ready'] as $state => $after) {
            $this->inShop(fn () => Import::query()->update(['state' => $state, 'why' => null, 'moved_at' => now()->subMinutes(10)]));
            DB::select('select wake_imports()');
            $this->assertSame($state, $this->import()->state);
            // An hour without its turn is only a long queue. An hour of silence after it began is death.
            $this->inShop(fn () => Import::query()->update(['moved_at' => now()->subHour(), 'turn_at' => null]));
            DB::select('select wake_imports()');
            $this->assertSame([$state, null], [$this->import()->state, $this->import()->why]);
            $this->inShop(fn () => Import::query()->update(['turn_at' => now()->subHour()]));
            DB::select('select wake_imports()');
            $this->assertSame([$after, 'stopped'], [$this->import()->state, $this->import()->why]);
        }
        $this->inShop(fn () => Import::query()->update(['moved_at' => now()->subDays(31)]));
        DB::select('select forget_imports()');
        $this->assertSame([0, 0], $this->inShop(fn () => [Import::query()->count(), ImportRow::query()->count()]));
    }

    public function test_when_all_places_for_photos_are_taken_the_row_waits_for_another_turn(): void
    {
        $this->site(['/product/1' => self::page(['name' => 'Honey', 'image' => 'https://cdn.example/1.jpg', 'offers' => self::offer(990)])]);
        $this->start();
        Sleep::fake(syncWithCarbon: true);
        $locks = array_map(fn (int $i) => Cache::lock("photos-open$i", 600), range(1, PhotoStore::OPEN_AT_ONCE));
        array_map(fn (Lock $lock) => $lock->get(), $locks);
        $this->bring();
        $this->assertSame(['bringing', null, 'waiting', 0], [$this->import()->state, $this->import()->turn_at, $this->row('Honey')->state, $this->inShop(fn () => Product::query()->count())]);
        Queue::assertPushed(fn (BringRows $job) => $job->delay === 60);

        array_map(fn (Lock $lock) => $lock->release(), $locks);
        $seat = $this->inShop(fn () => Member::query()->firstOrFail());
        app()->call([new BringRows($this->mine->id, $this->import()->id, $seat->id), 'handle']);
        $this->assertSame(['done', 0], [$this->import()->state, $this->row('Honey')->photos_missed]);
    }

    public function test_a_long_queue_loses_no_work(): void
    {
        $this->site(['/product/1' => self::page(['name' => 'Honey', 'offers' => self::offer(990)])]);
        $this->start();
        $this->assertNull($this->import()->turn_at);
        $this->post("/s/{$this->mine->slug}/products/import/bring", ['live' => false])->assertSessionHasNoErrors();
        $this->inShop(fn () => Import::query()->update(['moved_at' => now()->subHours(3)]));
        DB::select('select wake_imports()');
        $seat = $this->inShop(fn () => Member::query()->firstOrFail());
        app()->call([new BringRows($this->mine->id, $this->import()->id, $seat->id), 'handle']);
        $this->assertSame(['done', 1], [$this->import()->state, $this->inShop(fn () => Product::query()->count())]);

        // Work that never gets its turn has an end as well.
        $this->inShop(fn () => Import::query()->update(['state' => 'bringing', 'moved_at' => now()->subHours(7)]));
        DB::select('select wake_imports()');
        $this->assertSame('ready', $this->import()->state);
    }

    public function test_another_money_is_a_question_wherever_it_stands(): void
    {
        $tags = fn (string $which) => '<html><head><meta property="og:type" content="product"><meta property="og:title" content="Shirt"><meta property="'.$which.':amount" content="20.00"><meta property="'.$which.':currency" content="USD"></head></html>';
        $bare = ['@type' => 'Offer', 'price' => '20.00'];
        $pages = [
            'og tags' => [$tags('og:price'), 'USD'], 'product tags' => [$tags('product:price'), 'USD'],
            'around the offers' => [self::page(['name' => 'Shirt', 'offers' => ['@type' => 'AggregateOffer', 'priceCurrency' => 'USD', 'lowPrice' => '20', 'offers' => [$bare]]]), 'USD'],
            'around, inside the price' => [self::page(['name' => 'Shirt', 'offers' => ['@type' => 'AggregateOffer', 'priceSpecification' => ['priceCurrency' => 'USD'], 'offers' => [$bare]]]), 'USD'],
            'inside the price' => [self::page(['name' => 'Shirt', 'offers' => ['@type' => 'Offer', 'priceSpecification' => [['price' => '20.00', 'priceCurrency' => 'USD']]]]), 'USD'],
            'second kind' => [self::page(['@type' => 'ProductGroup', 'name' => 'Shirt', 'hasVariant' => [['size' => 'S', 'offers' => $bare], ['size' => 'M', 'offers' => self::offer('22', money: 'USD')]]]), 'USD'],
            'two of them' => [self::page(['name' => 'Shirt', 'offers' => [['name' => 'Here'] + self::offer('2000'), ['name' => 'Abroad'] + self::offer('20', money: 'USD')]]), '?'],
            'nonsense' => [self::page(['name' => 'Shirt', 'offers' => self::offer('20', money: "U\0".str_repeat('$', 260_000))]), '?'],
            'taka in words' => [self::page(['name' => 'Shirt', 'offers' => self::offer('2000', money: 'Tk.')]), 'BDT'],
        ];
        foreach ($pages as $what => [$page, $money]) {
            // Five a day are allowed, these are more.
            $this->travel(25)->hours();
            $this->inShop(fn () => Import::query()->update(['state' => 'left']));
            $this->site(['/product/1' => $page, '/product/2' => self::page(['name' => 'Honey', 'offers' => self::offer(990)])]);
            $this->start();
            $this->assertSame([$money, $money === 'BDT' ? null : 'price'], [$this->row('Shirt')->about['money'], $this->row('Shirt')->ask], $what);
            $this->assertNull($this->inShop(fn () => ImportRow::query()->where('import_id', $this->import()->id)->where('name', 'Honey')->firstOrFail())->ask, $what);
        }
    }

    public function test_a_shop_that_hides_its_money_is_read_and_asked_about(): void
    {
        $list = ['products' => [['id' => 2, 'title' => 'Mug', 'options' => [['name' => 'Title']], 'variants' => [['option1' => 'Default Title', 'price' => '300', 'available' => true]]]]];
        Http::fake(['old.example/robots.txt' => Http::response("User-agent: *\nDisallow: /meta.json"), 'old.example/products.json*' => Http::response($list), '*' => Http::response('', 404)]);
        $this->assertSame('ready', $this->start()->state);
        $this->assertSame(['?', 'price'], [$this->row('Mug')->about['money'], $this->row('Mug')->ask]);
    }

    public function test_kinds_that_did_not_come_along_are_said(): void
    {
        $prices = ['price' => '1000', 'regular_price' => '1000', 'currency_code' => 'BDT', 'currency_minor_unit' => 2];
        $kinds = array_map(fn (int $i) => ['id' => $i, 'attributes' => [['name' => 'Size', 'value' => "S$i"]]], range(1, 101));
        $all = array_map(fn (array $kind) => ['id' => $kind['id'], 'is_in_stock' => true, 'prices' => $prices], array_slice($kinds, 0, 100));
        Http::fake([
            '*type=variation&parent=10' => Http::response($all), '*type=variation&parent=20' => Http::response(array_slice($all, 0, 2)),
            '*products?per_page=100&page=1' => Http::response([
                ['id' => 10, 'name' => 'Tile', 'is_in_stock' => true, 'prices' => $prices, 'variations' => $kinds],
                ['id' => 20, 'name' => 'Cup', 'is_in_stock' => true, 'prices' => $prices, 'variations' => array_slice($kinds, 0, 2)],
            ]),
            '*' => Http::response('', 404),
        ]);
        $this->start();
        $this->assertSame([100, true, 2, false], [count($this->row('Tile')->about['kinds']), $this->row('Tile')->about['cut'], count($this->row('Cup')->about['kinds']), $this->row('Cup')->about['cut']]);
    }

    public function test_shopify_and_woocommerce_lists_are_read(): void
    {
        $shopify = ['products' => [
            ['id' => 1, 'title' => 'Shirt', 'body_html' => '<p>Soft</p>', 'product_type' => 'Men', 'options' => [['name' => 'Colour'], ['name' => 'Size'], ['name' => 'Fit']], 'images' => [['src' => 'https://cdn.example/1.jpg']],
                'variants' => [
                    ['option1' => 'Red', 'option2' => 'M', 'option3' => 'Slim', 'sku' => 'R', 'price' => '900.00', 'compare_at_price' => '1000.00', 'available' => false],
                    ['option1' => 'Blue', 'option2' => 'M', 'option3' => 'Slim', 'sku' => 'B', 'price' => '900.00', 'compare_at_price' => null, 'available' => true],
                ]],
            ['id' => 2, 'title' => 'Mug', 'options' => [['name' => 'Title']], 'variants' => [['option1' => 'Default Title', 'price' => '300', 'available' => true]]],
        ]];
        Http::fake(['old.example/products.json*' => Http::response($shopify), 'old.example/meta.json' => Http::response(['currency' => 'BDT']), '*' => Http::response('', 404)]);
        $this->start();
        $shirt = $this->row('Shirt')->about;
        $this->assertSame(['Colour', 'Size / Fit'], [$shirt['option1_name'], $shirt['option2_name']]);
        $this->assertSame([['Red', 'M / Slim', 100000, 90000, 0], ['Blue', 'M / Slim', 90000, null, null]], array_map(fn (array $k) => [$k['option1'], $k['option2'], $k['price'], $k['offer'], $k['stock']], $shirt['kinds']));
        $this->assertSame([null, ''], [$this->row('Mug')->about['option1_name'], $this->row('Mug')->about['kinds'][0]['option1']]);
        $this->bring();
        $this->assertSame(2, $this->inShop(fn () => Product::query()->count()));

        $prices = fn (string $price, string $regular, int $unit = 2) => ['price' => $price, 'regular_price' => $regular, 'currency_code' => 'BDT', 'currency_minor_unit' => $unit];
        $variation = fn (int $id, string $size) => ['id' => $id, 'attributes' => [['name' => 'Size', 'value' => $size]]];
        Http::swap(new Factory);
        Http::fake([
            'woo.example/wp-json/wc/store/v1/products?per_page=100&page=1' => Http::response([
                ['id' => 10, 'name' => 'Panjabi &#8211; white', 'description' => 'Fine', 'is_in_stock' => true, 'prices' => $prices('255000', '255000'), 'variations' => [$variation(11, 'M'), $variation(12, 'L')]],
                ['id' => 20, 'name' => 'Cap', 'is_in_stock' => true, 'low_stock_remaining' => 2, 'prices' => $prices('240', '300', 0), 'variations' => []],
            ]),
            'woo.example/wp-json/wc/store/v1/products?per_page=100&type=variation&parent=10' => Http::response([
                ['id' => 11, 'is_in_stock' => false, 'prices' => $prices('255000', '255000')], ['id' => 12, 'is_in_stock' => true, 'prices' => $prices('265000', '265000')],
            ]),
            '*' => Http::response('', 404),
        ]);
        $this->start('woo.example');
        $this->assertSame([['M', 255000, 0], ['L', 265000, null]], array_map(fn (array $k) => [$k['option1'], $k['price'], $k['stock']], $this->row("Panjabi \u{2013} white")->about['kinds']));
        // The number is only a hint: the seller counts.
        $this->assertSame([30000, 24000, 2, null], (fn (array $k) => [$k['price'], $k['offer'], $k['pieces'], $k['stock']])($this->row('Cap')->about['kinds'][0]));
    }

    /** @return TestResponse<Response> */
    private function sheet(string $content, string $name = 'products.csv'): TestResponse
    {
        $this->inShop(fn () => Import::query()->update(['state' => 'left']));

        return $this->post("/s/{$this->mine->slug}/products/import", ['file' => UploadedFile::fake()->createWithContent($name, $content), 'mine' => true]);
    }

    public function test_our_sample_sheet_and_the_catalogue_of_facebook_are_read(): void
    {
        $sample = $this->get("/s/{$this->mine->slug}/products/import/sheet")->assertOk()->getContent();
        $this->sheet((string) $sample)->assertSessionHasNoErrors();
        $this->assertSame('ready', $this->import()->state);
        $this->bring();
        $made = $this->inShop(fn () => Product::query()->with('variants.level')->orderBy('id')->get());
        $this->assertSame([2, [6, 4], 'রঙ', 'মাপ'], [$made->count(), $made[0]->variants->map(fn (Variant $v) => $v->level->on_hand)->all(), $made[0]->option1_name, $made[0]->option2_name]);
        $this->assertFalse($made[1]->variants[0]->level->counted);

        $facebook = "# help from Facebook\r\nid,title,description,availability,condition,price,link,image_link,brand,item_group_id,color,size\r\n"
            ."1,Saree,Nice,in stock,new,\"1,850.00 BDT\",https://x.example,https://cdn.example/1.jpg,B,G1,Red,\r\n2,Saree,Nice,out of stock,new,1850.00 BDT,https://x.example,https://cdn.example/2.jpg,B,G1,Blue,\r\n3,Watch,Fine,in stock,new,20 USD,https://x.example,,B,,,\r\n";
        $this->sheet($facebook)->assertSessionHasNoErrors();
        $saree = $this->row('Saree');
        $this->assertSame([[185000, null], [185000, 0]], array_map(fn (array $k) => [$k['price'], $k['stock']], $saree->about['kinds']));
        $this->assertSame([2, 'price'], [count($saree->about['photos']), $this->row('Watch')->ask]);
    }

    public function test_an_excel_file_is_read_and_a_trap_is_not(): void
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'x');
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues(['Name', 'Price', 'Stock', 'Description']));
        $writer->addRow(Row::fromValues(['Honey', 990.5, 12, '=cmd|calc']));
        $writer->close();
        $good = (string) file_get_contents($path);
        $this->sheet($good, 'list.xlsx')->assertSessionHasNoErrors();
        $this->assertSame([99050, 12], (fn (array $k) => [$k['price'], $k['pieces']])($this->row('Honey')->about['kinds'][0]));

        $zip = new \ZipArchive;
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('xl/worksheets/sheet1.xml', str_repeat('0', 60_000_000));
        $zip->close();
        $bomb = (string) file_get_contents($path);
        $this->assertLessThan(200_000, strlen($bomb));

        file_put_contents($path, $good);
        $zip->open($path);
        $xml = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        // The same long text in very many cells.
        $rows = implode('', array_map(fn (int $i) => "<row r=\"$i\">".str_repeat('<c t="s"><v>0</v></c>', 50).'</row>', range(3, 2000)));
        $zip->addFromString('xl/worksheets/sheet1.xml', str_replace('</sheetData>', "$rows</sheetData>", $xml));
        $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" count="1" uniqueCount="1"><si><t>'.str_repeat('a', 19_000).'</t></si></sst>');
        $zip->close();
        $many = (string) file_get_contents($path);

        // It says it is small and is not.
        $lie = $bomb;
        foreach (["PK\x03\x04" => 22, "PK\x01\x02" => 24] as $mark => $at) {
            $lie = substr_replace($lie, pack('V', 100), (int) strpos($lie, $mark) + $at, 4);
        }

        file_put_contents($path, $good);
        $zip->open($path);
        $zip->addFromString('xl/worksheets/sheet1.xml', (string) preg_replace('/<worksheet/', '<!DOCTYPE x [<!ENTITY a SYSTEM "file:///etc/passwd">]><worksheet', str_replace('Honey', '&a;', $xml), 1));
        $zip->close();
        $outside = (string) file_get_contents($path);
        @unlink($path);

        // Cells that are far to the right, a line that says it is wide, and one endless text.
        $with = function (string $line, ?string $texts = null) use ($path, $good, $xml): string {
            file_put_contents($path, $good);
            $zip = new \ZipArchive;
            $zip->open($path);
            $zip->addFromString('xl/worksheets/sheet1.xml', str_replace('</sheetData>', "$line</sheetData>", $xml));
            $texts !== null && $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><si>'.$texts.'</si></sst>');
            $zip->close();

            return (string) file_get_contents($path);
        };
        $far = $with(implode('', array_map(fn (int $i) => "<row r=\"$i\"><c r=\"XFD$i\"><v>1</v></c></row>", range(3, 2000))));
        $further = $with('<row r="3"><c r="ZZZZZZ3"><v>1</v></c></row>');
        $wide = $with('<row r="3" spans="1:90000000"><c r="A3"><v>1</v></c></row>');
        $endless = $with('<row r="3"><c r="A3" t="s"><v>0</v></c></row>', '<t>'.str_repeat('a', 9_000_000).'</t>');
        $pieces = $with('<row r="3"><c r="A3" t="s"><v>0</v></c></row>', str_repeat('<r><t>'.str_repeat('a', 1000).'</t></r>', 9000));
        $loose = array_map(fn (string $spans) => $with('<row r="3" spans="'.$spans.'"><c r="A3"><v>1</v></c></row>'), ['1:9e8', '1:'.str_repeat(' ', 200).'90000000', '1:+90000000', '1:2:90000000']);
        $nested = $with('<row r="3"><c r="A3" t="s"><v>0</v></c></row>', str_repeat('<t>'.str_repeat('a', 1000).'</t><si/><c/><comment><t>b</t></comment>', 9000));
        $row = $with('<row r="3">'.str_repeat('<c t="s"><v>0</v></c>', 900).'</row>', '<t>'.str_repeat('a', 100_000).'</t>');
        $hollow = $with('', str_repeat('<t/>', 5_000_000));
        $stuffed = $with('<row r="3"><c r="A3">'.str_repeat('<v/>', 5_000_000).'</c></row>');
        // Rows that say they are wide must not make room for more.
        $claimed = $with(implode('', array_map(fn (int $i) => "<row r=\"$i\" spans=\"1:900\"/>", range(3, 1000))).'<row r="1001"><c r="A1001" t="s"><v>0</v></c></row>', str_repeat('<t/>', 1_500_000));
        $ones = $with('', '<t>a</t></si>'.str_repeat('<si><t>a</t></si>', 1_500_000).'<si><t>a</t>');
        file_put_contents($path, $good);
        $zip = new \ZipArchive;
        $zip->open($path);
        $zip->addFromString('xl/styles.xml', '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><cellXfs>'.str_repeat('<xf numFmtId="0"/>', 1_500_000).'</cellXfs></styleSheet>');
        $zip->close();
        $styles = (string) file_get_contents($path);
        $commas = "name,price\nMug,300\n".str_repeat(',', 5_000_000);
        file_put_contents($path, $good);
        $zip = new \ZipArchive;
        $zip->open($path);
        $zip->addFromString('xl/worksheets/sheet1.xml', (string) preg_replace('/<sheetData>/', '<dimension ref="A1:XFD3000"/><sheetData>', (string) preg_replace('/<dimension[^>]*>/', '', $xml), 1));
        $zip->close();
        $dimension = (string) file_get_contents($path);
        $zip->open($path);
        $zip->addFromString('xl/worksheets/sheet1.xml', (string) preg_replace('/<sheetData>/', '<dimension ref="A1:XFD3000:A1"/><sheetData>', (string) preg_replace('/<dimension[^>]*>/', '', $xml), 1));
        $zip->close();
        $crooked = (string) file_get_contents($path);
        // A wrapper of a text around the styles hides none of them.
        $file = $with('');
        file_put_contents($path, $file);
        $zip->open($path);
        $zip->addFromString('xl/styles.xml', '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><cellXfs>'.str_repeat('<si>'.str_repeat('<xf numFmtId="14"/>', 900).'</si>', 300).'</cellXfs></styleSheet>');
        $zip->close();
        $wrapped = (string) file_get_contents($path);
        // Every word of a description may look different: that is a full list and no trap.
        $dressed = $with('<row r="3"><c r="A3" t="s"><v>0</v></c><c r="B3"><v>700</v></c></row>', implode('', array_map(fn () => '</si><si>'.str_repeat('<r><rPr><b/><sz val="11"/><color rgb="FF333333"/><rFont val="Arial"/></rPr><t>Ghee</t></r>', 12), range(1, 4000))));
        $usual = $with('<row r="3" spans="1:4"><c r="A3" t="inlineStr"><is><t>Ghee</t></is></c><c r="B3"><v>700</v></c><c r="D3" t="inlineStr"><is><t>'.str_repeat('ঘি ', 3000).'</t></is></c></row>');
        @unlink($path);

        foreach (['wrapped' => $wrapped, 'claimed' => $claimed, 'hollow' => $hollow, 'stuffed' => $stuffed, 'ones' => $ones, 'styles' => $styles, 'commas' => $commas, 'loose 1' => $loose[0], 'loose 2' => $loose[1], 'loose 3' => $loose[2], 'loose 4' => $loose[3], 'nested' => $nested, 'row' => $row, 'dimension' => $dimension, 'crooked' => $crooked, 'far' => $far, 'further' => $further, 'wide' => $wide, 'endless' => $endless, 'pieces' => $pieces, 'bomb' => $bomb, 'many' => $many, 'lie' => $lie, 'broken' => "PK\x03\x04".random_bytes(400), 'photo' => self::photo(), 'empty' => '', 'no names' => "a,b\n1,2\n", 'only names' => "name,price\n"] as $what => $file) {
            RateLimiter::clear("import-files:{$this->mine->id}");
            [$start, $peak] = [microtime(true), memory_get_peak_usage()];
            $this->sheet($file, 'list.xlsx')->assertSessionHasErrors('file');
            $this->assertLessThan(3.0, microtime(true) - $start, $what);
            $this->assertLessThan(120_000_000, memory_get_peak_usage() - $peak, $what);
        }
        RateLimiter::clear("import-files:{$this->mine->id}");
        $this->sheet($usual, 'list.xlsx')->assertSessionHasNoErrors();
        $this->assertSame(70000, $this->row('Ghee')->about['kinds'][0]['price']);
        RateLimiter::clear("import-files:{$this->mine->id}");
        $this->inShop(fn () => Import::query()->update(['state' => 'left']));
        $this->sheet($dressed, 'list.xlsx')->assertSessionHasNoErrors();
        $this->inShop(fn () => Import::query()->update(['state' => 'left']));
        $this->sheet($outside, 'list.xlsx')->assertSessionHasErrors('file');
        $this->assertSame(0, $this->inShop(fn () => ImportRow::query()->whereRaw("name || about::text like '%root:%'")->count()));
    }

    public function test_what_needs_a_proof_comes_as_a_draft(): void
    {
        $this->sheet("name,price,stock,description\nHoney,900,3,Cures diabetes\nMug,300,2,Holds tea\n");
        $this->get("/s/{$this->mine->slug}/products/import?tab=fine")->assertInertia(fn (Page $page) => $page->where('rows.0.claims', ['cures diabetes'])->where('rows.1.claims', []));
        $this->bring(true);
        $this->assertSame(['Honey' => 'draft', 'Mug' => 'live'], $this->inShop(fn () => Product::query()->orderBy('name')->pluck('status', 'name')->all()));
        $this->get("/s/{$this->mine->slug}/products/import?tab=here")->assertInertia(fn (Page $page) => $page->where('rows.0.claims', ['cures diabetes'])->where('rows.1.claims', []));
    }

    public function test_wrong_files_have_an_end_too(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $this->sheet("a,b\n1,2\n")->assertSessionHasErrors(['file' => __('import.sheet_names')]);
        }
        $this->sheet("name,price\nHoney,900\n")->assertSessionHasErrors(['file' => __('import.files_wait')]);
        $this->travel(61)->minutes();
        $this->sheet("name,price\nHoney,900\n")->assertSessionHasNoErrors();
    }

    public function test_a_list_made_to_fill_the_memory_is_not_read(): void
    {
        $full = '{"products":['.str_repeat('[],', 2_700_000).'[]]}';
        $many = (string) json_encode(['products' => array_map(fn (int $i) => ['id' => $i, 'title' => "Thing $i", 'variants' => [['price' => '10']]], range(1, 2000))]);
        foreach (['full' => $full, 'many' => $many] as $what => $list) {
            Http::swap(new Factory);
            Http::fake(['old.example/products.json*page=1' => Http::response($list, 200, ['Content-Type' => 'application/json']), '*' => Http::response('', 404)]);
            $this->inShop(fn () => Import::query()->update(['state' => 'left']));
            memory_reset_peak_usage();
            $before = memory_get_usage();
            $this->start();
            $this->assertLessThan(120_000_000, memory_get_peak_usage() - $before, $what);
            $this->assertSame($what === 'many' ? 250 : 0, $this->inShop(fn () => ImportRow::query()->where('import_id', $this->import()->id)->count()), $what);
        }
    }

    public function test_pages_made_to_be_slow_are_not(): void
    {
        $big = 3_000_000;
        $fill = fn (string $part): string => str_repeat($part, intdiv($big, strlen($part)));
        $slow = [
            $fill('<script'), $fill('<script '), $fill('<script type="application/ld+json">'), $fill('<meta '), $fill('<meta property="og:title"').'>', $fill('<a '), $fill('<a href'), '<a href'.$fill(' ').'>',
            '<script type="application/ld+json">'.json_encode(['@type' => 'Product', 'name' => 'A', 'category' => str_repeat(' ', 1_000_000), 'description' => str_repeat('<script', 200_000), 'offers' => self::offer(1)]).'</script>',
            '<script type="application/ld+json">'.json_encode(['@type' => 'ProductGroup', 'name' => 'A', 'hasVariant' => array_fill(0, 15_000, ['name' => str_repeat('<li ', 5), 'offers' => self::offer(1)])]).'</script>',
        ];
        foreach ($slow as $i => $page) {
            Http::swap(new Factory);
            Http::fake(['old.example/sitemap.xml' => Http::response('<urlset><url><loc>'.str_repeat(' ', 1_000_000).'</loc></url></urlset>'), 'old.example/' => Http::response($page), '*' => Http::response('', 404)]);
            $start = microtime(true);
            $all = (new ProductPages)->read(app(StrangerSite::class), 'https://old.example/');
            iterator_to_array($all ?? []);
            $this->assertLessThan(2.0, microtime(true) - $start, "page $i");
        }
    }

    public function test_a_site_without_an_end_is_left_when_the_time_is_over(): void
    {
        $this->site(array_fill_keys(array_map(fn (int $i) => "/product/$i", range(1, 50)), '<html>nothing</html>'));
        $this->inShop(fn () => Import::query()->create(['source' => 'site', 'place' => 'https://old.example/']));
        $asked = 0;
        $goOn = function () use (&$asked): bool {
            return ++$asked < 4;
        };
        $why = $this->inShop(fn () => app(KeepRows::class)($this->import(), (new ProductPages)->read(app(StrangerSite::class), 'https://old.example/') ?? [], $goOn));
        // The map, its rules, and four pages. Not all fifty.
        $this->assertSame(['time', 4], [$why, $asked]);
        Http::assertSentCount(6);

        $this->expectExceptionObject(new SiteFailed('time'));
        app(StrangerSite::class)->until(microtime(true) - 1)->get('https://old.example/product/1');
    }

    public function test_more_than_fits_is_said_and_not_hidden(): void
    {
        $this->sheet("name,price\n".implode('', array_map(fn (int $i) => "Thing $i,10\n", range(1, 305))))->assertSessionHasNoErrors();
        $this->assertSame(['ready', 'many', 300], [$this->import()->state, $this->import()->why, $this->inShop(fn () => ImportRow::query()->count())]);
        $this->assertSame('time', $this->inShop(fn () => app(KeepRows::class)($this->import(), [Found::of('k', 'n', '', null, null, null, [], [], null)], fn () => false)));
    }
}
