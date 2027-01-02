<?php

namespace Tests\Feature;

use App\Http\Middleware\KnowVisitor;
use App\Modules\Domains\Models\Domain;
use App\Modules\Watching\Live;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\PlanCase;

/** What a live server needs before it may start. */
class LiveTest extends PlanCase
{
    private const GOOD = [
        'app.debug' => false, 'app.key' => 'base64:x', 'app.url' => 'https://app.poshora.app', 'poshora.shop_domain' => 'poshora.app',
        'poshora.domains.target' => 'go.poshora.app', 'poshora.domains.bare_ip' => '', 'poshora.domains.driver' => 'cloudflare',
        'session.secure' => true, 'session.encrypt' => true, 'session.driver' => 'redis', 'cache.default' => 'redis', 'queue.default' => 'redis',
        'poshora.trusted_proxies' => '172.31.250.0/28', 'database.redis.default.password' => 'word', 'database.connections.pgsql.password' => 'word',
        'database.connections.owner.password' => '', 'app.maintenance.driver' => 'cache', 'app.maintenance.store' => 'redis',
        'logging.channels.daily.level' => 'warning', 'poshora.sms' => 'real', 'poshora.watch.on' => true, 'poshora.watch.phones' => '01711000001', 'poshora.watch.backup' => '/reports',
        'poshora.couriers.driver' => 'real', 'poshora.names.driver' => 'off', 'poshora.pay.driver' => 'real', 'poshora.inbox.driver' => 'real',
        'poshora.ads.driver' => 'real', 'poshora.ads.make' => 'off', 'poshora.writer.driver' => 'off', 'poshora.signs.driver' => 'off',
        'poshora.woo' => 'real', 'poshora.calls.driver' => 'off',
    ];

    public function test_good_settings_pass(): void
    {
        $this->live();
        $this->assertSame([], Live::faults());
        $this->assertSame(0, Artisan::call('live:check'));
        $this->assertStringContainsString('To know: WATCH_BEAT is empty', Artisan::output());
    }

    public function test_it_says_so_when_shops_and_sellers_live_under_one_name(): void
    {
        $says = fn () => str_contains(implode(' ', Live::notes()), 'same site as the seller side');
        foreach ([['app.example.app', 'shops.example.app', true], ['app.example.com.bd', 'example.com.bd', true], ['app.example.app', 'example-shops.app', false], ['app.one.com.bd', 'two.com.bd', false]] as [$app, $shops, $same]) {
            $this->live(['app.url' => "https://$app", 'poshora.shop_domain' => $shops]);
            $this->assertSame($same, $says(), "$app and $shops");
        }
    }

    #[DataProvider('wrong')]
    public function test_each_forgotten_setting_is_found(string $key, mixed $value, string $says): void
    {
        $this->live([$key => $value]);
        $faults = Live::faults();
        $this->assertCount(1, $faults, implode(' | ', $faults));
        $this->assertStringContainsString($says, $faults[0]);
        $this->assertSame(1, Artisan::call('live:check'));
    }

    /** @return array<string, array{string, mixed, string}> */
    public static function wrong(): array
    {
        return [
            'debug' => ['app.debug', true, 'APP_DEBUG'],
            'key' => ['app.key', '', 'APP_KEY'],
            'plain address' => ['app.url', 'http://app.poshora.app', 'https'],
            'local address' => ['app.url', 'https://localhost', 'APP_URL'],
            'example name' => ['poshora.shop_domain', 'poshora.test', 'SHOP_DOMAIN'],
            'bare' => ['poshora.domains.bare_ip', '127.0.0.1', 'DOMAIN_BARE_IP'],
            'every name' => ['poshora.domains.driver', 'local', 'DOMAIN_DRIVER'],
            'cookie' => ['session.secure', false, 'SESSION_SECURE_COOKIE'],
            'no proxy' => ['poshora.trusted_proxies', '', 'one'],
            'any proxy' => ['poshora.trusted_proxies', '0.0.0.0/0', 'everybody'],
            'star' => ['poshora.trusted_proxies', '*', 'everybody'],
            'memory without a password' => ['database.redis.default.password', null, 'REDIS_PASSWORD'],
            'password of the example' => ['database.connections.pgsql.password', 'local_only', 'DB_PASSWORD'],
            'rights of the owner' => ['database.connections.owner.password', 'word', 'DB_OWNER_PASSWORD'],
            'practice money' => ['poshora.pay.driver', 'practice', 'PAY_DRIVER'],
            'practice shop' => ['poshora.woo', 'practice', 'WOO_DRIVER'],
            'nobody watches' => ['poshora.watch.phones', '', 'WATCH'],
            'nobody hears of the backup' => ['poshora.watch.backup', '', 'WATCH_BACKUP'],
            'sms in a file' => ['poshora.sms', 'log', 'SMS_DRIVER'],
            'maintenance in one container' => ['app.maintenance.driver', 'file', 'MAINTENANCE'],
        ];
    }

    public function test_the_small_server_gets_a_yes_only_for_names_of_live_shops(): void
    {
        $this->enter();
        Domain::query()->forceCreate(['host' => 'www.rongdhonu.com', 'bare' => 'rongdhonu.com', 'state' => 'live', 'started_at' => now(), 'live_at' => now()]);
        $this->get('/up/name?domain=Rongdhonu.com')->assertOk();
        foreach (['?domain=other.com', '?domain=www.rongdhonu.com', '?domain[]=x', '', '?domain='.str_repeat('a', 300)] as $asked) {
            $this->get("/up/name$asked")->assertNotFound();
        }
    }

    public function test_only_the_front_server_says_who_the_visitor_is(): void
    {
        $seen = function (array $server): ?string {
            $request = Request::create('/', server: $server);
            (new KnowVisitor)->handle($request, fn () => response('ok'));

            return $request->headers->get('X-Forwarded-For');
        };
        $this->assertSame('203.0.113.9', $seen(['VISITOR_IP' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1']));
        $this->assertSame('2001:db8::9', $seen(['VISITOR_IP' => '2001:db8::9']));
        // A header can only become HTTP_VISITOR_IP. Without a front server all stays as it was.
        $this->assertSame('198.51.100.1', $seen(['HTTP_VISITOR_IP' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '198.51.100.1']));
        $this->assertNull($seen(['VISITOR_IP' => 'nobody']));
        $this->assertStringContainsString('env VISITOR_IP {client_ip}', (string) file_get_contents(base_path('server/Caddyfile')));
    }

    /** An address with a key in it opens an order, a shop's door or a payment. The list of visits must not keep it. */
    public function test_the_list_of_visits_keeps_no_keys_of_addresses(): void
    {
        $front = (string) file_get_contents(base_path('server/Caddyfile'));
        $this->assertSame(2, preg_match_all('~request>uri regexp "([^"]+)" "\$\{1\}\$\{2\}"~', $front, $found));
        $this->assertSame($found[1][0], $found[1][1]);
        $kept = fn (string $uri): string => (string) preg_replace('~'.$found[1][0].'~', '$1$2', $uri);

        $seen = 0;
        foreach (Route::getRoutes()->getRoutes() as $route) {
            foreach ($route->wheres as $name => $shape) {
                if (preg_match('/^[PR]*\[[0-9a-zA-Z]+(?:-[0-9a-zA-Z]+)*\]\{(2[0-9]|[3-9][0-9])\}$/', $shape, $long) !== 1) {
                    continue;
                }
                $key = (str_starts_with($shape, 'P') ? 'P' : '').str_repeat('7', (int) $long[1]);
                $uri = '/'.ltrim((string) preg_replace(['/\{'.$name.'\??\}/', '/\{[a-z_]+\??\}/'], [$key, '1'], $route->uri()), '/');
                $this->assertStringContainsString($key, $uri);
                $this->assertStringNotContainsString($key, $kept($uri), $route->uri());
                $seen++;
            }
        }
        $this->assertGreaterThan(15, $seen);
        $this->assertSame(['/draft/', '/search', '/s/rongdhonu/orders/12', '/o/'], array_map($kept, ['/draft/12.1799999999.abc-def/home', '/search?q=01712345678', '/s/rongdhonu/orders/12?q=x', '/o/'.str_repeat('a', 32).'/pay?x=1']));
    }

    /** Else it is handed out again while the first one still runs, and a letter or a parcel goes twice. */
    public function test_no_job_may_take_longer_than_its_queue_waits(): void
    {
        $seen = 0;
        foreach ([...(glob(app_path('Modules/*/Jobs/*.php')) ?: []), app_path('Modules/Signs/DrawSigns.php')] as $file) {
            $class = 'App'.str_replace([app_path(), '/', '.php'], ['', '\\', ''], $file);
            $this->assertTrue(class_exists($class), $class);
            $takes = (new ReflectionClass($class))->getDefaultProperties()['timeout'] ?? 60;
            $waits = config('queue.connections.'.(str_contains((string) file_get_contents($file), "onConnection('slow')") ? 'slow' : 'redis').'.retry_after');
            $this->assertLessThanOrEqual($waits - 20, $takes, $class);
            $seen++;
        }
        $this->assertGreaterThan(30, $seen);

        // Horizon ends a worker that is asked to stop after the time of its group, whatever the job itself may take.
        $this->assertGreaterThanOrEqual(300, config('horizon.defaults.orders.timeout'));
        foreach ((array) config('horizon.defaults') as $name => $group) {
            $this->assertLessThan(config('queue.connections.redis.retry_after'), $group['timeout'], (string) $name);
        }
    }

    /** @param array<string, mixed> $but */
    private function live(array $but = []): void
    {
        $this->app['env'] = 'production';
        config([...self::GOOD, ...$but]);
    }
}
