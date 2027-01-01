<?php

namespace Tests\Feature;

use App\Http\Middleware\HandleInertiaRequests;
use App\Modules\Accounts\Models\User;
use App\Modules\Buying\Actions\Buy;
use App\Modules\Help\LookIn;
use App\Modules\Help\SupportLook;
use App\Modules\Leaving\CloseShop;
use App\Modules\Orders\Actions\WriteOrder;
use App\Modules\Orders\Basket;
use App\Modules\Orders\Buyer;
use App\Modules\Orders\StaffOrder;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Support\Tenancy\Tenant;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Page;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\EveryTable;
use Tests\TestCase;

/** One of us sees a shop only while its owner says so, changes nothing, and leaves a trace. */
final class SupportLookTest extends TestCase
{
    use EveryTable;

    private const US = '+8801712000050';

    /** Never for us, with the reason in the name of the group. */
    private const CLOSED_TO_US = [
        'inbox' => ['inbox', 'inbox.lines', 'inbox.photo', 'inbox.chat'],
        'people who asked for a call' => ['bookings', 'calls', 'calls.sound'],
        'keys' => ['made-ads', 'made-ads.one', 'ads', 'couriers.accounts', 'pay', 'pay.keys', 'pay.number'],
        'files and papers with full numbers' => ['accounts.file', 'orders.print', 'data', 'data.take', 'imports.sheet', 'stock.labels', 'returns.photo'],
        'forms and helpers of forms' => ['orders.new', 'orders.edit', 'orders.message', 'orders.goods', 'orders.campaigns', 'find', 'payouts.new', 'couriers.areas', 'purchases.new', 'purchases.goods', 'products.new', 'coupons.new', 'landing.new', 'sheets.code', 'stock.count', 'pictures.pick', 'pictures.file', 'posters.goods', 'posts.new'],
        'for the owner' => ['staff', 'domain', 'name.buy', 'begin', 'plan', 'plan.back', 'plan.bill', 'balance', 'closed', 'help', 'help.photo'],
    ];

    private User $owner;

    private User $us;

    private Shop $shop;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private_photos');
        Storage::fake('photos');
        $this->owner = $this->person();
        $this->shop = $this->shop($this->owner);
        // Made outside of what the test takes back by itself, as in HelpTest: the website may not add one of us.
        $this->away();
        DB::connection('owner')->table('users')->insert(['phone' => self::US, 'name' => 'Nadia', 'locale' => 'en']);
        $this->beforeApplicationDestroyed($this->away(...));
        $this->assertSame(0, Artisan::call('help:person', ['phone' => '01712000050']));
        $this->us = User::query()->where('phone', self::US)->sole();
        $this->withKey($this->us);
    }

    private function away(): void
    {
        $id = DB::connection('owner')->table('users')->where('phone', self::US)->value('id');
        DB::connection('owner')->table('support_people')->where('user_id', $id)->delete();
        DB::connection('owner')->table('users')->where('id', $id)->delete();
    }

    /** @return array<string, string> */
    private function asInertia(): array
    {
        return ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())];
    }

    private function letIn(int $hours = 1): void
    {
        $this->actingAs($this->owner)->withSession(['proved_at' => now()->getTimestamp()])->post('/s/rongdhonu/help/look', ['hours' => $hours])->assertSessionHasNoErrors()->assertRedirect('/s/rongdhonu/help');
    }

    public function test_every_page_of_a_shop_was_decided_on(): void
    {
        $names = [];
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 's/{shop}') && in_array('GET', $route->methods(), true)) {
                $names[] = (string) $route->getName();
            }
        }
        $decided = [...LookIn::PAGES, ...array_merge(...array_values(self::CLOSED_TO_US))];
        $this->assertSame([], array_values(array_diff($names, $decided)), 'Say in LookIn or here whether we may see these pages.');
        $this->assertSame([], array_values(array_diff($decided, $names)));
        $this->assertSame([], array_values(array_intersect(LookIn::PAGES, array_merge(...array_values(self::CLOSED_TO_US)))));
    }

    public function test_only_the_owner_lets_us_in_and_it_ends(): void
    {
        $this->actingAs($this->us)->get('/s/rongdhonu')->assertNotFound();
        $manager = $this->person('+8801712000005', 'Rina');
        $this->seat($this->shop, $manager, Role::Manager);
        $this->actingAs($manager)->withSession(['proved_at' => now()->getTimestamp()])->post('/s/rongdhonu/help/look', ['hours' => 1])->assertForbidden();
        $this->get('/s/rongdhonu/help')->assertInertia(fn (Page $page) => $page->where('look', null));
        $this->actingAs($this->owner)->withSession(['proved_at' => null])->post('/s/rongdhonu/help/look', ['hours' => 1])->assertRedirect('/prove');
        $this->withSession(['proved_at' => now()->getTimestamp()])->post('/s/rongdhonu/help/look', ['hours' => 500])->assertSessionHasErrors('hours');
        $this->actingAs($this->us)->get('/help-desk/rongdhonu')->assertInertia(fn (Page $page) => $page->where('look', null));

        $this->letIn();
        $this->actingAs($this->us)->get('/help-desk/rongdhonu')->assertInertia(fn (Page $page) => $page->whereType('look', 'string'));
        $this->get('/s/rongdhonu')->assertOk()->assertSee('"role":"support"', false)->assertSee('"looks_until":"2', false);
        $this->get('/s/rongdhonu', $this->asInertia())->assertJsonPath('props.seat.role', 'support')->assertJsonPath('props.seat.name', 'Nadia');
        // Another shop has not said yes, and a stranger is not one of us.
        $stranger = $this->person('+8801712000009', 'Karim');
        $this->shop($stranger, 'karim-store');
        $this->actingAs($this->us)->get('/s/karim-store')->assertNotFound();
        $this->actingAs($stranger)->get('/s/rongdhonu')->assertNotFound();

        $this->actingAs($this->owner)->get('/s/rongdhonu/help')->assertInertia(fn (Page $page) => $page->whereType('look.until', 'string')->has('look.seen', 1)->where('look.seen.0.by', 'Nadia')->where('look.seen.0.part', 'today'));
        $this->delete('/s/rongdhonu/help/look')->assertRedirect('/s/rongdhonu/help');
        $this->actingAs($this->us)->get('/s/rongdhonu')->assertNotFound();

        $this->letIn(24);
        $this->letIn(1);
        $this->actingAs($this->us)->get('/s/rongdhonu')->assertOk();
        $this->travel(61)->minutes();
        $this->get('/s/rongdhonu')->assertNotFound();
        $this->travelBack();
        app(Tenant::class)->enter($this->shop);
        $this->assertSame(1, SupportLook::query()->whereNull('ended_at')->count());
        $this->assertSame([3, 1], [DB::table('audit_entries')->where('action', 'support.let_in')->count(), DB::table('audit_entries')->where('action', 'support.ended')->count()]);
    }

    public function test_whoever_leaves_us_or_has_no_second_step_sees_nothing(): void
    {
        $this->letIn();
        app(Tenant::class)->actAs($this->us->id);
        $this->assertSame(1, DB::table('user_keys')->where('user_id', $this->us->id)->delete());
        $this->actingAs($this->us)->get('/s/rongdhonu')->assertNotFound();
        $this->withKey($this->us);
        $this->get('/s/rongdhonu')->assertOk();
        Artisan::call('help:person', ['phone' => '01712000050', '--off' => true]);
        $this->get('/s/rongdhonu')->assertNotFound();
    }

    public function test_every_open_page_works_without_a_change_and_without_a_full_number(): void
    {
        Queue::fake();
        app(Tenant::class)->actAs($this->owner->id);
        app(Tenant::class)->enter($this->shop);
        $this->fillEveryTable($this->shop);
        app(Tenant::class)->enter($this->shop);
        $first = fn (string $table): int => (int) DB::table($table)->min('id');
        $ids = [
            'order' => $first('orders'), 'payout' => $first('payouts'), 'purchase' => $first('purchases'), 'supplier' => $first('suppliers'), 'customer' => $first('customers'),
            'coupon' => $first('coupons'), 'landing' => $first('landing_pages'), 'product' => $first('products'), 'variant' => $first('variants'), 'sheet' => $first('stock_sheets'), 'review' => $first('reviews'), 'post' => $first('posts'),
            'which' => 0, 'shows' => 'live', 'photo' => $first('product_photos'),
        ];
        $rows = fn (): array => collect($this->shopTables())->reject(fn (string $table) => $table === 'audit_entries')->mapWithKeys(fn (string $table) => [$table => md5((string) json_encode(DB::table($table)->where('shop_id', $this->shop->id)->get()->sort()->values()))])->all();
        $before = $rows();
        $numbers = DB::table('customers')->pluck('phone')->merge(DB::table('orders')->pluck('phone'))->map(fn (string $phone) => substr($phone, -10))->unique()->all();
        $this->assertNotSame([], $numbers);

        $this->actingAs($this->us);
        $wrong = [];
        foreach (LookIn::PAGES as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route);
            $path = route($name, ['shop' => 'rongdhonu', ...array_intersect_key($ids, array_flip($route->parameterNames())), ...($name === 'payouts.owed' ? ['courier' => 'steadfast'] : [])], false);
            foreach ([[], $this->asInertia()] as $headers) {
                $answer = $this->get($path, $headers);
                // The sample has no file behind its pictures, and a return that is checked goes to its order.
                in_array($answer->getStatusCode(), match ($name) {
                    // The shop itself, with a pass that shows its look and nothing of its buyers.
                    'look.frame', 'preview' => [302],
                    'reviews.photo', 'posters.photo', 'posters.logo' => [200, 404], 'returns.show', 'payouts.show', 'imports' => [200, 302], default => [200]
                }, true) ?: $wrong[] = "$name $path: ".$answer->getStatusCode().' '.($answer->exception?->getMessage() ?? '');
                foreach ($name === 'look.frame' || $name === 'preview' ? [] : $numbers as $number) {
                    $this->assertStringNotContainsString($number, (string) $answer->getContent(), $name);
                }
                $this->assertDoesNotMatchRegularExpression('~/o/[a-z0-9]{32}~i', str_replace('\/', '/', (string) $answer->getContent()), $name);
            }
        }
        $this->assertSame([], $wrong);
        foreach (array_merge(...array_values(self::CLOSED_TO_US)) as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route);
            $path = route($name, ['shop' => 'rongdhonu', ...array_fill_keys(array_diff($route->parameterNames(), ['shop']), match ($name) {
                'plan.back' => 'P'.str_repeat('A', 24), 'pay.number' => 'bank', default => 1,
            })], false);
            $this->get($path)->assertForbidden();
        }

        app(Tenant::class)->actAs($this->owner->id);
        app(Tenant::class)->enter($this->shop);
        $this->assertSame($before, $rows());
        Queue::assertNothingPushed();
        // One line for each page, although every page was opened twice.
        $seen = DB::table('audit_entries')->where('action', 'support.looked')->pluck('after')->map(fn (string $after) => json_decode($after, true)['name'])->all();
        $this->assertEqualsCanonicalizing(LookIn::PAGES, $seen);
        $this->assertSame([$this->us->id], DB::table('audit_entries')->where('action', 'support.looked')->distinct()->pluck('user_id')->all());
    }

    public function test_a_hidden_number_cannot_be_searched_for(): void
    {
        app(Tenant::class)->actAs($this->owner->id);
        app(Tenant::class)->enter($this->shop);
        $this->fillEveryTable($this->shop);
        app(Tenant::class)->enter($this->shop);
        $order = DB::table('orders')->orderBy('id')->first(['number', 'phone', 'name']) ?? $this->fail('No order.');
        DB::table('suppliers')->update(['phone' => '+8801899777666']);
        $this->letIn();
        $rows = fn (string $path): int => count($this->get($path, $this->asInertia())->assertOk()->json('props.'.(['products' => 'products', 'stock' => 'variants'][Str::before(Str::after($path, 'rongdhonu/'), '?')] ?? 'rows')) ?? $this->fail("$path has no rows."));

        foreach (['/orders?all=1&q=' => $order->phone, '/customers?q=' => DB::table('customers')->value('phone'), '/purchases/suppliers?q=' => '+8801899777666'] as $path => $phone) {
            foreach ([substr($phone, -10), '0'.substr($phone, -10), $phone, substr($phone, 5, 6)] as $part) {
                $this->actingAs($this->us);
                $this->assertSame(0, $rows("/s/rongdhonu$path".rawurlencode($part)), "$path $part");
            }
            $this->actingAs($this->owner);
            $this->assertGreaterThan(0, $rows("/s/rongdhonu$path".substr($phone, 5, 6)), $path);
        }
        // The same when somebody typed it into a name or onto a bill. What is the same from end to end is found.
        app(Tenant::class)->actAs($this->owner->id);
        app(Tenant::class)->enter($this->shop);
        $first = fn (string $table) => DB::table($table)->where('id', DB::table($table)->min('id'));
        $size = DB::table('variants')->orderBy('id')->first(['id', 'price']) ?? $this->fail('No size.');
        app(WriteOrder::class)->take(new StaffOrder(new Buyer('Labonee 01733-444555', '+8801819336200', 'House 14', 'dhaka'), Basket::of([$size->id => 1]), 0, 0, $size->price), 'hand', (string) Str::uuid());
        $first('suppliers')->update(['name' => 'Karim 01733-444555']);
        $first('customers')->update(['name' => 'Labonee 01733-444555']);
        app(Buy::class)(['day' => now('Asia/Dhaka')->format('Y-m-d'), 'supplier_id' => (int) DB::table('suppliers')->min('id'), 'transport' => 0, 'paid' => 0, 'how' => null, 'bill' => 'B-01733-444555', 'note' => null], [(int) DB::table('variants')->min('id') => ['quantity' => 1, 'amount' => 100]], (string) Str::uuid());
        $first('products')->update(['name' => 'Saree 01733-444555']);
        $first('variants')->update(['sku' => 'S-01733-444555']);
        foreach (['/orders?all=1' => 'e 0173', '/customers?' => 'e 0173', '/purchases/suppliers?' => 'm 0173', '/purchases?' => 'B-0173', '/products?' => 'e 0173', '/stock?' => 'S-0173'] as $path => $start) {
            foreach ([$start, '01733', '33-4', '3', '০১৭৩৩', '１'] as $part) {
                $this->actingAs($this->us);
                $this->assertSame(0, $rows("/s/rongdhonu$path&q=".rawurlencode($part)), "$path $part");
            }
            $this->actingAs($this->owner);
            $this->assertGreaterThan(0, $rows("/s/rongdhonu$path&q=".rawurlencode($start)), $path);
        }
        $this->actingAs($this->us);
        $this->assertSame([1, 1], [$rows('/s/rongdhonu/purchases?q=b-01733-444555'), $rows('/s/rongdhonu/stock?q=S-01733-444555')]);
        $this->assertSame(1, $rows("/s/rongdhonu/orders?all=1&q=$order->number"));
        $this->assertGreaterThan(0, $rows('/s/rongdhonu/orders?all=1&q=labon'));
    }

    public function test_the_shop_sees_what_was_opened_however_it_was_typed(): void
    {
        $this->letIn();
        $this->actingAs($this->us);
        $long = str_repeat('a', 300);
        foreach (['/s/rongdhonu/orders?all=1&q=x', '/s/rongdhonu/%6Frders?q=x&all=1', '/s/rongdhonu/orders?q=x&all=1#top', "/s/rongdhonu/customers?q={$long}1", "/s/rongdhonu/customers?q={$long}2", '/s/rongdhonu/settings?/orders'] as $path) {
            $this->get($path)->assertOk();
        }
        app(Tenant::class)->enter($this->shop);
        $pages = DB::table('audit_entries')->where('action', 'support.looked')->orderBy('id')->pluck('after')->map(fn (string $after) => json_decode($after, true)['page'])->all();
        $this->assertCount(4, $pages);
        $this->assertSame('/orders?all=1&q=x', $pages[0]);
        $this->assertNotSame($pages[1], $pages[2]);
        $this->assertStringStartsWith('/settings?', $pages[3]);
        // Nothing is cut off, and what is too long to be read is not opened.
        $this->get('/s/rongdhonu/customers?'.str_repeat('a', 220).'=1&q=x')->assertOk();
        $this->get('/s/rongdhonu/customers?'.str_repeat('a', 2000).'=1&q=x')->assertStatus(414);
        app(Tenant::class)->enter($this->shop);
        $this->assertStringEndsWith('&q=x', json_decode((string) DB::table('audit_entries')->where('action', 'support.looked')->orderByDesc('id')->value('after'), true)['page']);
    }

    public function test_every_visit_of_every_one_of_us_is_there_to_read(): void
    {
        $this->letIn();
        app(Tenant::class)->enter($this->shop);
        $look = SupportLook::query()->sole();
        $tuhin = $this->person('+8801712000051', 'Tuhin');
        $this->actingAs($this->us)->get('/s/rongdhonu/customers')->assertOk();
        // The second person is a stand-in: the website may not make one of us.
        $request = Request::create('/s/rongdhonu/customers');
        $request->setRouteResolver(fn () => Route::getRoutes()->getByName('customers')?->bind($request));
        $request->setUserResolver(fn () => $tuhin);
        app(Tenant::class)->enter($this->shop);
        foreach ([1, 2] as $_) {
            app(Tenant::class)->actAs($tuhin->id);
            app(LookIn::class)->pass($request, $this->shop, $tuhin, $look, fn () => redirect('/'));
        }
        $this->assertSame(2, DB::table('audit_entries')->where('action', 'support.looked')->count());

        $this->actingAs($this->us);
        for ($i = 0; $i < 51; $i++) {
            $this->get("/s/rongdhonu/offers?n=$i")->assertOk();
        }
        $this->actingAs($this->owner)->get('/s/rongdhonu/help')->assertInertia(fn (Page $page) => $page->has('look.seen', 50)->where('look.parts', ['offers' => 51, 'customer/title' => 2])->where('look.before', null)->whereType('look.after', 'string'));
        $this->get('/s/rongdhonu/help?seen=2')->assertInertia(fn (Page $page) => $page->has('look.seen', 3)->where('look.seen.2.part', 'customer/title')->where('look.after', null));
    }

    public function test_a_pass_for_the_shop_page_ends_with_the_look(): void
    {
        $this->letIn();
        $this->actingAs($this->us);
        $frame = (string) $this->get('/s/rongdhonu/look/frame/live')->headers->get('Location');
        $visit = (string) $this->get('/s/rongdhonu/preview')->headers->get('Location');
        $of = fn (User $who): string => (string) $this->actingAs($who)->get('/s/rongdhonu/look/frame/live')->headers->get('Location');
        $owners = $of($this->owner);
        $open = fn (string $address): int => $this->get($address)->getStatusCode();
        $this->assertSame([200, 302, 200], [$open($frame), $open($visit), $open($owners)]);

        app('url')->setRequest(Request::create((string) config('app.url')));
        $this->actingAs($this->owner)->delete(route('help.look.end', 'rongdhonu'))->assertRedirect();
        $this->assertSame([404, 404, 200], [$open($frame), $open($visit), $open($owners)]);
        // The number of another look in its place is not signed.
        $this->assertSame(404, $open((string) preg_replace('~(/draft/live\.\d+\.)\d+\.~', '$1', $frame)));
    }

    public function test_a_closed_shop_lets_nobody_of_us_in(): void
    {
        $this->letIn(24);
        $this->actingAs($this->us)->get('/s/rongdhonu')->assertOk();
        app(Tenant::class)->actAs($this->owner->id);
        app(Tenant::class)->enter($this->shop);
        app(CloseShop::class)->close($this->shop);
        $this->get('/s/rongdhonu')->assertNotFound();
        app(Tenant::class)->enter($this->shop);
        app(CloseShop::class)->reopen($this->shop);
        $this->get('/s/rongdhonu')->assertNotFound();
        // Also when it was closed by another way than the button.
        $this->letIn(24);
        DB::table('shops')->where('id', $this->shop->id)->update(['status' => 'closed']);
        $this->actingAs($this->us)->get('/s/rongdhonu')->assertNotFound();
    }

    public function test_nothing_can_be_changed(): void
    {
        $this->letIn();
        $this->actingAs($this->us)->from('/s/rongdhonu/settings')->post('/s/rongdhonu/pause')->assertForbidden();
        $this->from('/s/rongdhonu/settings')->post('/s/rongdhonu/settings', ['name' => 'Ours now'], ['X-Inertia' => 'true'])->assertStatus(303)->assertRedirect('/s/rongdhonu/settings')->assertSessionHas('note');
        $this->delete('/s/rongdhonu/help/look')->assertForbidden();
        $this->assertSame(['Rongdhonu', 'draft'], [$this->shop->refresh()->name, $this->shop->status]);

        // And if a page tried to, the database would say no.
        app(Tenant::class)->actAs($this->us->id);
        app(Tenant::class)->enter($this->shop);
        $request = Request::create('/s/rongdhonu');
        $request->setRouteResolver(fn () => Route::getRoutes()->getByName('today')?->bind($request));
        $try = fn (Closure $page) => app(LookIn::class)->pass($request, $this->shop, $this->us, SupportLook::current() ?? $this->fail('It is not open.'), $page);
        try {
            $try(fn () => DB::table('shops')->where('id', $this->shop->id)->update(['name' => 'Ours now']));
            $this->fail('It was written.');
        } catch (QueryException $e) {
            $this->assertSame('25006', $e->getCode());
        }
        // A page that is not understood is not shown.
        $this->expectExceptionMessage('');
        $this->expectException(HttpException::class);
        $try(fn () => response('Call +8801712000099'));
    }

    public function test_the_database_says_who_and_until_when(): void
    {
        app(Tenant::class)->enter($this->shop);
        app(Tenant::class)->actAs($this->owner->id);
        $look = SupportLook::query()->create(['hours' => 24])->refresh();
        $this->assertEqualsWithDelta(24 * 60, now()->diffInMinutes($look->until), 1);
        foreach (['user_id', 'until', 'hours'] as $column) {
            $this->assertFalse(DB::scalar("select has_column_privilege('poshora_app', 'support_looks', ?, 'UPDATE')", [$column]));
        }
        $look->update(['ended_at' => now()->addYear()]);
        $this->assertTrue($look->refresh()->ended_at?->isBefore(now()->addMinute()));
        app(Tenant::class)->actAs($this->us->id);
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Only the owner lets us in');
        SupportLook::query()->create(['hours' => 1]);
    }

    public function test_a_long_text_of_signs_is_read_in_no_time(): void
    {
        $start = hrtime(true);
        foreach (['13%20', '1 3 - ', '+1%2', '017%', '%13%14'] as $piece) {
            LookIn::text(str_repeat($piece, 5000));
            LookIn::text('1'.str_repeat(' ', 20000).'3'.str_repeat($piece, 2000).'x');
        }
        $this->assertLessThan(2000, (hrtime(true) - $start) / 1e6);
    }

    public function test_numbers_are_hidden_however_they_are_written(): void
    {
        foreach (['+8801712345678', '01712345678', '8801712345678', '1712345678', '01712-345678', '0171 234 5678', '+880 1712-345678', '০১৭১২৩৪৫৬৭৮', '+৮৮০১৭১২ ৩৪৫৬৭৮'] as $number) {
            $hidden = LookIn::text("Call $number now");
            $this->assertStringStartsWith('Call 01*******', $hidden, $number);
            $this->assertStringEndsWith(' now', $hidden);
            $this->assertSame(strlen('Call 01******* now') + strlen(mb_substr($number, -2)), strlen($hidden));
        }
        // Every sign that somebody puts between the digits, the digits of every script, and numbers of other kinds.
        foreach ([
            '01712/345678', '01712,345678', '01712_345678', '01712*345678', '01712+345678', '01712·345678', '017:12345678', '[017]12345678', "01712\u{2013}345678", "01712\u{2011}345678",
            "01712\u{200B}345678", "01712\u{200D}345678", '01712 - 345678', '01712%20345678', '0171234567801812345678', '０１７１２３４５６７８', '٠١٧١٢٣٤٥٦٧٨', '०१७१२३४५६७८',
            // However many signs there are.
            '01712    345678', '01712-----345678', '0 - - - 1 - - - 7 - - - 1 - - - 2 - - - 3 - - - 4 - - - 5 - - - 6 - - - 7 - - - 8', "01712\n\n\n\n\n345678", '01712'.str_repeat(' ', 500).'345678', '01712'.str_repeat('%20', 60).'345678',
            '01712%345678', '01712%20345%678', '+44     20     7946     0958', '+971      50 123 4567',
            '+971 50 123 4567', '00971501234567', '971501234567', '+91 98765 43210', '919876543210', '+44 20 7946 0958', '02-9876543', '031 2345678',
        ] as $number) {
            $hidden = LookIn::text("Call $number now 5");
            $this->assertLessThanOrEqual(5, preg_match_all('/\p{Nd}/u', $hidden), "$number: $hidden");
            $this->assertMatchesRegularExpression('/^Call .*\*{7}.* now 5$/u', $hidden);
        }
        $this->assertSame('Call 01*******78 or 01*******79', LookIn::text('Call 01712345678 or 01812345679'));
        foreach ([
            '2026-12-31T20:15:00+06:00', '2026-12-19 15:00:00+06', '2026-12-31 15:00:12.123456+06', '05/11/2026', '19.12.2026', '09:00 - 21:00', '10:00-20:00', 'Order 1001, 1850.00', '1,500.00 x 2 = 3,000.00',
            'INV-20261231-0042', '12345678901234567890', '8941100500019', '/s/rongdhonu/orders/1024?all=1',
        ] as $other) {
            $this->assertSame($other, LookIn::text($other));
        }
        $this->assertSame('https://a.example/o/', LookIn::text('https://a.example/o/'.str_repeat('aB3', 10).'xy'));
    }
}
