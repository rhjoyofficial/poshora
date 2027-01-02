<?php

namespace Tests\Feature;

use App\Modules\Accounts\Models\User;
use App\Modules\Ads\AdDesk;
use App\Modules\Ads\Jobs\SendAdEvent;
use App\Modules\Ads\Models\AdAccount;
use App\Modules\Ads\Models\AdEvent;
use App\Modules\Ads\Sale;
use App\Modules\Catalogue\Models\Product;
use App\Modules\Catalogue\Models\Variant;
use App\Modules\Domains\Models\Domain;
use App\Modules\Orders\Actions\MoveOrder;
use App\Modules\Orders\Enums\OrderState;
use App\Modules\Orders\Models\Order;
use App\Modules\Shopfront\Models\ShopFront;
use App\Modules\Shopfront\Preview;
use App\Modules\Shops\Enums\Role;
use App\Modules\Shops\Models\Shop;
use App\Modules\Stock\Enums\Kind;
use App\Modules\Stock\StockBook;
use App\Support\Hosts;
use App\Support\Tenancy\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Page;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** Which ad brought an order: counted once, told to nobody else, and never in the way of the order. */
final class AdsTest extends TestCase
{
    private const SHOP = 'http://rongdhonu.poshora.test';

    private const META = '1234567890123456';

    private const TIKTOK = 'CABC1234DEF5678GHI90';

    private const KEY = 'EAAB-secret-key-that-nobody-may-ever-see-again-9XyZ';

    private User $owner;

    private Shop $shop;

    private Variant $sari;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        app()->bind(AdDesk::class, fn () => new AdDesk);
        $this->owner = $this->person();
        $this->shop = $this->shop($this->owner);
        $this->inShop(function (): void {
            $this->shop->update(['status' => 'live']);
            ShopFront::mine()->update(['delivery_dhaka' => 7000, 'delivery_outside' => 13000]);
            $product = Product::query()->create(['name' => 'Blue sari', 'status' => 'live']);
            $this->sari = Variant::query()->create(['product_id' => $product->id, 'price' => 185000]);
            app(StockBook::class)->move($this->sari->id, Kind::Opening, 50);
        });
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $work
     * @return T
     */
    private function inShop(\Closure $work): mixed
    {
        return app(Tenant::class)->run($this->shop, $work);
    }

    private function connect(string $place = 'meta', ?string $key = self::KEY, ?string $code = null): void
    {
        $this->inShop(fn () => AdAccount::query()->create(['place' => $place, 'code' => $code ?? ($place === 'meta' ? self::META : self::TIKTOK), 'secret' => $key, 'key_end' => $key === null ? null : substr($key, -4)]));
    }

    /**
     * @param  array<string, string>  $headers
     * @return TestResponse<Response>
     */
    private function buy(array $headers = []): TestResponse
    {
        return $this->withUnencryptedCookies(['basket' => "{$this->sari->id}.1", '_fbp' => 'fb.1.1767052800000.1234567890', '_fbc' => 'not one of theirs', 'ttclid' => 'E.C.P.abcdefghij-123'])
            ->withHeaders(['User-Agent' => 'Phone 1.0'] + $headers)
            ->post(self::SHOP.'/checkout', [
                'key' => (string) Str::uuid(), 'name' => 'Labonee Akter', 'phone' => '01819-336200', 'address' => 'House 14, Road 3, Dhanmondi',
                'area' => 'dhaka', 'seen_dhaka' => 192000, 'seen_outside' => 198000,
            ])->assertStatus(303);
    }

    private function order(): Order
    {
        return $this->inShop(fn () => Order::query()->latest('id')->firstOrFail());
    }

    /** Does what the scheduler and the worker do, and says how many were handed out. */
    private function work(): int
    {
        $due = DB::select('select * from ad_events_due(500)');
        foreach ($due as $row) {
            (new SendAdEvent((int) $row->shop_id, (int) $row->id))->handle(app(Tenant::class), app(AdDesk::class));
        }

        return count($due);
    }

    private function later(): void
    {
        $this->inShop(fn () => AdEvent::query()->where('state', 'waiting')->update(['try_at' => now()->subMinute()]));
    }

    /** @return list<string> */
    private function states(): array
    {
        return $this->inShop(fn () => array_values(AdEvent::query()->orderBy('id')->pluck('state')->all()));
    }

    private function rules(string $path): string
    {
        return (string) $this->get(self::SHOP.$path)->assertOk()->headers->get('Content-Security-Policy');
    }

    /**
     * @param  TestResponse<Response>  $page
     * @return array<string, mixed> what the page counts
     */
    private function counted(TestResponse $page): array
    {
        preg_match('/data-ads="([^"]+)"/', (string) $page->getContent(), $found);

        return json_decode(html_entity_decode($found[1] ?? '', ENT_QUOTES), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_a_shop_without_ads_stays_as_closed_as_before(): void
    {
        $product = "/product/{$this->sari->product_id}";
        $this->assertSame("default-src 'none'; img-src 'self' data:; style-src 'self'; script-src 'self'; font-src 'self'; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'", $this->rules($product));
        $this->get(self::SHOP.$product)->assertDontSee('data-ad', false)->assertDontSee('ads-', false);
        $this->buy()->assertRedirect(self::SHOP."/o/{$this->order()->token}")->assertCookieMissing('placed');
        $this->assertSame([], $this->states());
    }

    public function test_only_the_pages_without_private_things_count(): void
    {
        $this->connect();
        $this->connect('tiktok');
        $told = 'Meta, TikTok';

        $product = $this->get(self::SHOP."/product/{$this->sari->product_id}?ttclid=E.C.P.abcdefghij-123")->assertOk()->assertSee($told)->assertPlainCookie('ttclid', 'E.C.P.abcdefghij-123');
        $counted = $this->counted($product);
        $this->assertSame(['meta' => self::META, 'tiktok' => self::TIKTOK], $counted['codes']);
        $this->assertSame(['ViewContent', 1850, (string) $this->sari->product_id], [$counted['event']['name'], $counted['event']['value'], $counted['event']['goods'][0]['id']]);
        $product->assertDontSee(self::KEY)->assertDontSee('9XyZ');
        $rules = (string) $product->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("script-src 'self' https://connect.facebook.net https://analytics.tiktok.com", $rules);
        $this->assertStringNotContainsString('unsafe', $rules);

        $this->withUnencryptedCookie('basket', "{$this->sari->id}.1");
        $this->get(self::SHOP.'/basket')->assertSee('data-ad-checkout', false);
        $this->get(self::SHOP.'/?ttclid='.urlencode('<script>alert(1)</script>'))->assertCookieMissing('ttclid');

        // Here a buyer types a phone and an address, or the address of the page is a secret.
        $this->buy();
        foreach (['/checkout', "/o/{$this->order()->token}"] as $path) {
            $page = $this->get(self::SHOP.$path)->assertOk()->assertDontSee('data-ads', false)->assertSee($told);
            $this->assertStringNotContainsString('facebook', (string) $page->headers->get('Content-Security-Policy'));
        }

        // Nor can a program on another page of the shop fetch it, or read its address in the list of pages.
        $order = "/o/{$this->order()->token}";
        $this->get(self::SHOP.$order, ['Sec-Fetch-Dest' => 'document'])->assertOk()->assertHeader('Referrer-Policy', 'origin')->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');
        $this->withUnencryptedCookie('placed', $this->order()->token);
        foreach ([$order, '/thanks/order'] as $path) {
            foreach (['empty', 'iframe', 'image'] as $for) {
                $page = $this->get(self::SHOP.$path, ['Sec-Fetch-Dest' => $for])->assertForbidden();
                $this->assertStringNotContainsString($this->order()->token, $page->getContent().$page->headers->get('Location'));
            }
        }
    }

    public function test_an_order_is_counted_on_a_page_that_gives_nothing_away(): void
    {
        $this->connect();
        $this->buy()->assertRedirect(self::SHOP.'/thanks');
        $order = $this->order();

        $page = $this->withUnencryptedCookie('placed', $order->token)->get(self::SHOP.'/thanks')->assertOk()->assertSee((string) $order->number)->assertSee('noindex', false);
        $event = $this->counted($page)['event'];
        $this->assertSame(['Purchase', 1920, substr(hash('sha256', "ad event of $order->token"), 0, 32)], [$event['name'], $event['value'], $event['id']]);
        foreach ([$order->token, 'Labonee', 'Akter', '336200', 'Dhanmondi'] as $private) {
            $page->assertDontSee($private);
        }
        $this->get(self::SHOP.'/thanks/order')->assertStatus(303)->assertRedirect(self::SHOP."/o/$order->token");

        foreach (['', 'x', str_repeat('0', 32)] as $odd) {
            $this->withUnencryptedCookie('placed', $odd)->get(self::SHOP.'/thanks')->assertRedirect(self::SHOP);
        }
    }

    public function test_our_server_tells_meta_once_and_without_the_phone(): void
    {
        $this->connect();
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);
        $this->buy();
        $order = $this->order();

        $this->assertSame([1, 0], [$this->work(), $this->work()]);
        $this->assertSame(['sent'], $this->states());
        $this->assertNull($this->inShop(fn () => AdEvent::query()->sole()->visit));
        $this->assertSame('ok', $this->inShop(fn () => AdAccount::query()->sole()->state));

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) use ($order): bool {
            $event = $request['data'][0];
            $this->assertSame('https://graph.facebook.com/v27.0/'.self::META.'/events', $request->url());
            $this->assertSame(self::KEY, $request['access_token']);
            $this->assertSame(['Purchase', Sale::idOf($order), $order->created_at->timestamp, 'website'], [$event['event_name'], $event['event_id'], $event['event_time'], $event['action_source']]);
            $this->assertSame(['client_user_agent' => 'Phone 1.0', 'fbp' => 'fb.1.1767052800000.1234567890'], $event['user_data']);
            $this->assertEquals(['currency' => 'BDT', 'value' => 1920, 'content_type' => 'product', 'contents' => [['id' => (string) $this->sari->product_id, 'quantity' => 1, 'item_price' => 1850]]], $event['custom_data']);
            $this->assertStringNotContainsString($order->token, $request->body());

            return true;
        });
    }

    public function test_with_the_owners_word_phone_and_name_go_as_a_code(): void
    {
        $this->inShop(fn () => ShopFront::mine()->update(['ads_match' => true]));
        $this->connect();
        $this->connect('tiktok');
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1]), 'business-api.tiktok.com/*' => Http::response(['code' => 0, 'message' => 'OK'])]);
        $this->get(self::SHOP)->assertSee(__('shopfront.ads_told_match', [], 'bn'));
        $this->buy();
        $this->assertSame(2, $this->work());
        $this->assertSame(['sent', 'sent'], $this->states());

        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'facebook') && $request['data'][0]['user_data']['ph'] === [hash('sha256', '8801819336200')]
            && $request['data'][0]['user_data']['fn'] === [hash('sha256', 'labonee')] && $request['data'][0]['user_data']['client_ip_address'] === '127.0.0.1');
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'tiktok') && $request->hasHeader('Access-Token', self::KEY) && $request['event_source_id'] === self::TIKTOK
            && (array) $request['data'][0]['user'] === ['user_agent' => 'Phone 1.0', 'ip' => '127.0.0.1', 'ttclid' => 'E.C.P.abcdefghij-123', 'phone' => hash('sha256', '+8801819336200')]
            && $request['data'][0]['event_id'] === Sale::idOf($this->order()));
        Http::assertSent(fn (Request $request) => ! str_contains($request->body(), '1819336200') && ! str_contains($request->body(), 'Labonee') && ! str_contains($request->body(), 'Dhanmondi'));
    }

    #[DataProvider('switches')]
    public function test_the_owners_word_counts_only_for_buyers_who_were_told(bool $before, bool $after): void
    {
        $this->inShop(fn () => ShopFront::mine()->update(['ads_match' => $before]));
        $this->connect();
        Http::fake(['*' => Http::response(['events_received' => 1])]);
        $this->buy();
        $this->inShop(fn () => ShopFront::mine()->update(['ads_match' => $after]));
        $this->work();
        Http::assertSent(fn (Request $request) => array_keys($request['data'][0]['user_data']) === ['client_user_agent', 'fbp']);
    }

    /** @return array<string, array{bool, bool}> */
    public static function switches(): array
    {
        return ['switched off since' => [true, false], 'switched on since' => [false, true]];
    }

    public function test_an_order_that_must_be_confirmed_first_waits_for_it(): void
    {
        $this->inShop(fn () => ShopFront::mine()->update(['ads_count_on' => 'confirmed']));
        $this->connect();
        Http::fake(['graph.facebook.com/*' => Http::response(['events_received' => 1])]);
        $this->buy();
        $order = $this->order();
        $this->assertNull($this->counted($this->withUnencryptedCookie('placed', $order->token)->get(self::SHOP.'/thanks'))['event']);
        $this->assertSame(0, $this->work());

        $this->inShop(fn () => app(MoveOrder::class)($order->id, OrderState::Confirmed, $order->version, true));
        $this->assertSame([1, 0], [$this->work(), $this->work()]);
        $this->assertSame(['sent'], $this->states());
    }

    public function test_nobody_is_counted_who_does_not_want_it_or_is_the_owner(): void
    {
        $this->connect();
        $this->buy(['Sec-GPC' => '1'])->assertRedirect(self::SHOP."/o/{$this->order()->token}");
        $this->assertSame([], $this->states());
        $this->withHeaders(['Sec-GPC' => '1'])->get(self::SHOP)->assertOk()->assertDontSee('data-ads', false)->assertDontSee('facebook', false);
        $this->flushHeaders();

        $this->inShop(fn () => $this->shop->update(['status' => 'draft']));
        $pass = Str::after(Preview::link($this->shop, 'orchard'), 'pass=');
        $this->withUnencryptedCookie(Preview::COOKIE, $pass)->get(self::SHOP)->assertOk()->assertSee('Blue sari')->assertDontSee('data-ads', false);
    }

    public function test_tag_manager_works_only_on_the_shops_own_domain(): void
    {
        $this->connect('google', null, 'GTM-AB12CD3');
        $this->get(self::SHOP)->assertOk()->assertDontSee('GTM-', false);
        $this->buy()->assertRedirect(self::SHOP."/o/{$this->order()->token}");

        $this->inShop(fn () => Domain::query()->create(['host' => 'www.rongdhonu.com', 'state' => 'live', 'started_at' => now(), 'live_at' => now()]));
        $page = $this->get('http://www.rongdhonu.com/')->assertOk();
        $this->assertSame(['google' => 'GTM-AB12CD3'], $this->counted($page)['codes']);
        preg_match("/script-src 'self' 'nonce-([^']{20,})' 'strict-dynamic' https:\\/\\/www.googletagmanager.com;/", (string) $page->headers->get('Content-Security-Policy'), $found);
        $nonce = $found[1] ?? $this->fail('There is no nonce.');
        $this->assertStringNotContainsString('unsafe', (string) $page->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString($nonce, (string) $this->get('http://www.rongdhonu.com/')->headers->get('Content-Security-Policy'));
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('answers')]
    public function test_every_answer_has_its_end(string $place, int $status, array $body, bool $knewUs, string $event, string $account): void
    {
        $this->connect($place);
        $this->inShop(fn () => AdAccount::query()->update(['heard_at' => $knewUs ? now() : null]));
        Http::fake(['*' => Http::response($body, $status)]);
        $log = Log::spy();
        $this->buy();
        $this->work();

        $this->assertSame([$event], $this->states());
        $this->assertSame($account, $this->inShop(fn () => AdAccount::query()->sole()->state));
        $this->assertSame(0, $this->work());
        $log->shouldNotHaveReceived('error');
    }

    /** @return array<string, array{string, int, array<string, mixed>, bool, string, string}> */
    public static function answers(): array
    {
        return [
            'meta, key ended' => ['meta', 400, ['error' => ['code' => 190]], true, 'waiting', 'refused'],
            'meta, no such number' => ['meta', 400, ['error' => ['code' => 100, 'error_subcode' => 33]], true, 'waiting', 'refused'],
            'meta, no right' => ['meta', 403, ['error' => ['code' => 200]], true, 'waiting', 'refused'],
            'meta, did not like it' => ['meta', 400, ['error' => ['code' => 100]], true, 'failed', 'new'],
            'meta, did not like the first one ever' => ['meta', 400, ['error' => ['code' => 100]], false, 'waiting', 'refused'],
            'meta, busy' => ['meta', 400, ['error' => ['code' => 4]], true, 'waiting', 'new'],
            'meta, down' => ['meta', 502, [], true, 'waiting', 'new'],
            'meta, a strange page' => ['meta', 200, ['hello' => 'there'], true, 'waiting', 'new'],
            'tiktok, wrong key' => ['tiktok', 200, ['code' => 40105], true, 'waiting', 'refused'],
            'tiktok, not their number' => ['tiktok', 200, ['code' => 40002], false, 'waiting', 'refused'],
            'tiktok, did not like it' => ['tiktok', 200, ['code' => 40002], true, 'failed', 'new'],
            'tiktok, busy' => ['tiktok', 200, ['code' => 40100], true, 'waiting', 'new'],
            'tiktok, down' => ['tiktok', 200, ['code' => 50000], true, 'waiting', 'new'],
            'tiktok, no answer inside' => ['tiktok', 200, [], true, 'waiting', 'new'],
        ];
    }

    public function test_what_waited_goes_out_with_the_new_key(): void
    {
        $this->connect();
        Http::fake(['*' => Http::sequence()->push(['error' => ['code' => 190]], 400)->push(['events_received' => 1])]);
        $this->buy();
        $this->work();
        $this->later();
        $this->assertSame(0, $this->work(), 'Nothing is told with a key that was refused.');

        $this->inShop(fn () => AdEvent::query()->update(['try_at' => now()->addHours(12)]));
        $this->save(['keys' => ['meta' => str_replace('9XyZ', 'NEW1', self::KEY)]])->assertSessionHasNoErrors();
        $this->assertTrue($this->inShop(fn () => AdEvent::query()->where('try_at', '<=', now())->exists()));
        // The clock of the database stands still inside a test.
        $this->later();
        $this->assertSame(1, $this->work());
        $this->assertSame(['sent'], $this->states());
    }

    public function test_a_fault_with_ads_never_costs_an_order(): void
    {
        $this->connect();
        AdEvent::creating(fn () => throw new QueryException('pgsql', 'insert', [], new \RuntimeException('full')));
        $this->buy()->assertRedirect(self::SHOP.'/thanks');
        $this->assertSame('Labonee Akter', $this->order()->name);
        AdEvent::flushEventListeners();
        AdEvent::clearBootedModels();
    }

    public function test_somebody_works_on_the_queue(): void
    {
        $this->assertMatchesRegularExpression('/queue:work .*--queue=\S*'.(new SendAdEvent(1, 1))->queue.'\b/', (string) file_get_contents(base_path('compose.yaml')));
    }

    /**
     * @param  array<string, mixed>  $change
     * @return TestResponse<Response>
     */
    private function save(array $change = []): TestResponse
    {
        $this->actingAs($this->owner);
        $page = $this->get(config('app.url').'/s/rongdhonu/ads')->assertOk()->viewData('page')['props'];

        return $this->from('/s/rongdhonu/ads')->post(config('app.url').'/s/rongdhonu/ads', array_replace_recursive([
            'codes' => array_column($page['places'], 'code', 'name'), 'keys' => [], 'count_on' => $page['count_on'], 'match' => $page['match'], 'seen' => $page['seen'],
        ], $change));
    }

    public function test_the_number_is_found_in_what_was_pasted(): void
    {
        $this->save(['codes' => [
            'meta' => "<script>\n!function(f,b,e,v,n,t,s){}(window, document,'script');\nfbq('init', '".self::META."');\nfbq('track', 'PageView');\n</script>",
            'tiktok' => "ttq.load('".self::TIKTOK."');ttq.page();", 'google' => ' gtm-ab12cd3 ',
        ], 'keys' => ['meta' => ' '.self::KEY.' ']])->assertSessionHasNoErrors();
        $this->assertEquals(['meta' => self::META, 'tiktok' => self::TIKTOK, 'google' => 'GTM-AB12CD3'], $this->inShop(fn () => AdAccount::query()->toBase()->pluck('code', 'place')->all()));

        $page = $this->get(config('app.url').'/s/rongdhonu/ads')->assertInertia(fn (Page $page) => $page->where('places.0.key_end', '9XyZ')->where('places.0.state', 'new')->where('places.1.key_end', null));
        $this->assertStringNotContainsString(self::KEY, (string) $page->getContent());
        $kept = $this->inShop(fn () => DB::table('audit_entries')->where('action', 'ads.saved')->get()->toJson().DB::table('ad_accounts')->get()->toJson());
        $this->assertStringContainsString(self::META, $kept);
        $this->assertStringNotContainsString(self::KEY, $kept);

        // A box left empty takes the place away, and its key with it.
        $this->save(['codes' => ['meta' => '', 'tiktok' => '', 'google' => '']])->assertSessionHasNoErrors();
        $this->assertSame(0, $this->inShop(fn () => AdAccount::query()->count()));
    }

    /**
     * @param  array<string, mixed>  $change
     */
    #[DataProvider('mistakes')]
    public function test_a_mistake_is_said_at_its_place(array $change, string $where): void
    {
        $this->connect();
        $this->save($change)->assertSessionHasErrors($where);
        $this->assertSame(self::META, $this->inShop(fn () => AdAccount::query()->sole()->code));
        $this->assertStringNotContainsString('secret-key', (string) json_encode(session()->all()));
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function mistakes(): array
    {
        return [
            'too short' => [['codes' => ['meta' => '12345']], 'codes.meta'],
            'a script' => [['codes' => ['tiktok' => '"><script>alert(1)</script>']], 'codes.tiktok'],
            'another number of google' => [['codes' => ['google' => 'G-ABC1234567']], 'codes.google'],
            'half a key' => [['keys' => ['meta' => 'EAAB-secret-key']], 'keys.meta'],
            'a key without a number' => [['codes' => ['tiktok' => ''], 'keys' => ['tiktok' => self::KEY]], 'codes.tiktok'],
            'another number with the old key' => [['codes' => ['meta' => '9999999999999999']], 'keys.meta'],
            'confirmed without a key' => [['codes' => ['tiktok' => self::TIKTOK], 'count_on' => 'confirmed'], 'keys.tiktok'],
            'an old page' => [['seen' => 'old'], 'seen'],
            'no such moment' => [['count_on' => 'never'], 'count_on'],
        ];
    }

    public function test_only_those_who_set_up_the_shop_get_here(): void
    {
        $this->connect();
        $this->seat($this->shop, $packer = $this->person('+8801712000002', 'Rafi'), Role::OrderStaff);
        foreach ([[$packer, 403], [$this->person('+8801712000003', 'Karim'), 404]] as [$who, $status]) {
            $this->actingAs($who);
            $this->get(config('app.url').'/s/rongdhonu/ads')->assertStatus($status);
            $this->post(config('app.url').'/s/rongdhonu/ads', [])->assertStatus($status);
        }
        $this->assertSame(Hosts::admin(), parse_url((string) config('app.url'), PHP_URL_HOST));
    }
}
