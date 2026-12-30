<?php

namespace Tests\Feature;

use App\Support\SiteFailed;
use App\Support\StrangerSite;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class StrangerSiteTest extends TestCase
{
    /** @param array<string, list<string>> $names */
    private function site(array $names = []): StrangerSite
    {
        return new StrangerSite(fn (string $host) => $names[$host] ?? ['93.184.215.14'], 0);
    }

    private function why(callable $work): string
    {
        try {
            $work();
        } catch (SiteFailed $e) {
            return $e->why;
        }

        return 'read';
    }

    #[DataProvider('traps')]
    public function test_an_address_that_is_no_public_site_is_never_asked(string $url): void
    {
        Http::fake();
        $this->assertSame('address', $this->why(fn () => $this->site()->get($url)));
        Http::assertNothingSent();
    }

    /** @return array<string, array{string}> */
    public static function traps(): array
    {
        $all = ['http://127.0.0.1/', 'http://127.1/', 'http://2130706433/', 'http://0x7f000001/', 'http://0177.0.0.1/', 'http://[::1]/', 'http://[::ffff:10.0.0.1]/',
            'http://169.254.169.254/latest/meta-data', 'http://localhost/', 'http://postgres/', 'http://shop.example:5432/', 'https://shop.example:80/', 'http://shop.example:443/',
            'file:///etc/passwd', 'gopher://shop.example/', 'ftp://shop.example/', 'javascript:alert(1)', 'http://me:secret@shop.example/', 'http://shop.example\\@127.0.0.1/',
            "http://shop.example/\r\nHost: inside", 'http:///nothing', 'http://shop.example.127.0.0.1/', 'http://１２７.０.０.１/', 'http://shop.123/', '//shop.example/', ''];

        return array_combine(array_map(fn (string $url) => json_encode($url) ?: $url, $all), array_map(fn (string $url) => [$url], $all));
    }

    #[DataProvider('insides')]
    public function test_a_name_that_points_inside_is_never_asked(string $ip): void
    {
        Http::fake();
        $this->assertFalse(StrangerSite::isPublic($ip));
        $site = $this->site(['shop.example' => ['93.184.215.14', $ip]]);
        $this->assertSame('address', $this->why(fn () => $site->get('https://shop.example/')));
        Http::assertNothingSent();
    }

    /** @return array<string, array{string}> */
    public static function insides(): array
    {
        $all = ['0.0.0.0', '10.1.2.3', '100.64.0.1', '100.127.255.255', '127.0.0.1', '127.255.255.254', '169.254.169.254', '172.16.0.1', '172.31.255.255', '192.0.0.8', '192.0.2.1',
            '192.168.1.1', '198.18.0.1', '198.19.255.255', '198.51.100.7', '203.0.113.9', '224.0.0.1', '239.255.255.255', '240.0.0.1', '255.255.255.255',
            '::', '::1', '::ffff:127.0.0.1', '::ffff:93.184.215.14', '64:ff9b::a00:1', 'fc00::1', 'fd12::1', 'fe80::1', 'fec0::1', 'ff02::1', '2001:db8::1', '2002:7f00:1::', '2001::1', '100::1', 'nonsense'];

        return array_combine($all, array_map(fn (string $ip) => [$ip], $all));
    }

    public function test_real_addresses_are_public(): void
    {
        foreach (['8.8.8.8', '100.63.255.255', '100.128.0.1', '172.15.0.1', '172.32.0.1', '192.0.1.1', '198.17.0.1', '198.20.0.1', '223.255.255.255', '2606:4700::1111', '2a00:1450:4001::200e', '2404:6800::1'] as $ip) {
            $this->assertTrue(StrangerSite::isPublic($ip), $ip);
        }
    }

    public function test_the_line_goes_to_the_address_that_was_checked(): void
    {
        $seen = [];
        Http::fake(function (Request $request, array $options) use (&$seen) {
            $seen[] = [$request->url(), $options['curl'][CURLOPT_RESOLVE], $options['allow_redirects'], $options['proxy'], $options['decode_content']];

            return Http::response('ok');
        });
        $this->site(['six.example' => ['2606:4700::1111']])->get('https://six.example/a', polite: false);
        $this->site()->get('http://shop.example/b', polite: false);

        $this->assertSame([
            ['https://six.example/a', ['six.example:443:[2606:4700::1111]'], false, '', false],
            ['http://shop.example/b', ['shop.example:80:93.184.215.14'], false, '', false],
        ], $seen);
    }

    public function test_every_jump_is_checked_like_the_first(): void
    {
        foreach (['http://127.0.0.1/' => 'address', 'http://inside.example/' => 'address', 'file:///etc/passwd' => 'address', '//inside.example/x' => 'address', 'http://shop.example:8080/' => 'address'] as $to => $why) {
            Http::swap(new Factory);
            Http::fake(['shop.example/robots.txt' => Http::response('', 404), 'shop.example/*' => Http::response('', 302, ['Location' => $to]), '*' => Http::response('inside')]);
            $this->assertSame($why, $this->why(fn () => $this->site(['inside.example' => ['10.0.0.5']])->get('https://shop.example/a')), $to);
        }

        Http::swap(new Factory);
        Http::fake(['*/robots.txt' => Http::response('', 404), 'shop.example/a' => Http::response('', 301, ['Location' => '/b?c=1']), 'shop.example/b*' => Http::response('', 302, ['Location' => 'https://www.shop.example/d']),
            'www.shop.example/d' => Http::response('there'), 'round.example/*' => Http::response('', 302, ['Location' => '/again'])]);
        $page = $this->site()->get('https://shop.example/a');
        $this->assertSame(['https://www.shop.example/d', 'there'], [$page->url, $page->body]);
        $this->assertSame('jumps', $this->why(fn () => $this->site()->get('https://round.example/')));
    }

    public function test_a_page_that_is_too_large_or_silent_is_left(): void
    {
        Http::fake(['big.example/*' => Http::response(str_repeat('a', 2001)), 'gone.example/*' => Http::failedConnection()]);
        $this->assertSame('silent', $this->why(fn () => $this->site()->get('https://big.example/', 2000, false)));
        $this->assertSame('silent', $this->why(fn () => $this->site()->get('https://gone.example/', 2000, false)));
        $this->assertSame('unknown', $this->why(fn () => $this->site(['none.example' => []])->get('https://none.example/')));
    }

    public function test_it_reads_only_what_the_site_leaves_open(): void
    {
        $robots = "User-agent: OtherBot\nDisallow: /\n\nUser-agent: *\nDisallow: /admin/\nDisallow: /*.json$\nAllow: /admin/open\nDisallow:\n";
        Http::fake(['shop.example/robots.txt' => Http::response($robots), 'us.example/robots.txt' => Http::response("User-agent: *\nAllow: /\nUser-agent: x\nUser-agent: ShopImport\nDisallow: /p"), '*' => Http::response('ok')]);
        $site = $this->site();
        foreach (['/' => 'read', '/product/1' => 'read', '/admin/' => 'unwelcome', '/admin/open' => 'read', '/products.json' => 'unwelcome', '/products.json?page=2' => 'read'] as $path => $why) {
            $this->assertSame($why, $this->why(fn () => $site->get("https://shop.example$path")), $path);
        }
        $this->assertSame('unwelcome', $this->why(fn () => $site->get('https://us.example/product')));
        Http::assertSentCount(6);
    }

    public function test_the_signs_in_the_rules_are_read_as_meant(): void
    {
        foreach (['/a*z$' => ['/az', '/abcz', '/azz'], '/*.json$' => ['/x.json', '/a.json.json'], '/a*b*c' => ['/abc', '/axbxcx'], '/a$' => ['/a'], '/*' => ['/', '/x'], '/a*$' => ['/a', '/ab']] as $rule => $closed) {
            foreach (['/az', '/abcz', '/azz', '/x.json', '/a.json.json', '/x.jsonp', '/abc', '/axbxcx', '/acb', '/a', '/ab', '/', '/x', '/b'] as $path) {
                Http::swap(new Factory);
                Http::fake(['*/robots.txt' => Http::response("User-agent: *\nDisallow: $rule"), '*' => Http::response('ok')]);
                // The same meaning, said in the slow way.
                $meant = preg_match('#^'.str_replace(['\*', '\$'], ['.*', '$'], preg_quote($rule, '#')).'#', $path) === 1;
                in_array($path, $closed, true) && $this->assertTrue($meant, "$rule $path");
                $this->assertSame($meant ? 'unwelcome' : 'read', $this->why(fn () => $this->site()->get("https://shop.example$path")), "$rule $path");
            }
        }
    }

    public function test_rules_made_to_keep_us_busy_cost_nothing(): void
    {
        $many = str_repeat("User-agent: *\n", 1000).str_repeat("Disallow: /x\n", 990);
        $stars = "User-agent: *\n".str_repeat('Disallow: /'.str_repeat('*a', 240)."b\n", 990);
        foreach ([$many, $stars] as $robots) {
            Http::swap(new Factory);
            Http::fake(['*/robots.txt' => Http::response($robots), '*' => Http::response('ok')]);
            [$start, $before] = [microtime(true), memory_get_usage()];
            $site = $this->site();
            $this->assertSame('read', $this->why(fn () => $site->get('https://shop.example/'.str_repeat('a', 1900))));
            $this->assertLessThan(1.0, microtime(true) - $start);
            $this->assertLessThan(8_000_000, memory_get_usage() - $before);
        }
    }

    public function test_what_people_type_becomes_an_address(): void
    {
        foreach (['shop.example' => 'https://shop.example/', ' HTTPS://Shop.Example/a?b=1#c ' => 'https://shop.example/a?b=1', 'http://shop.example.' => 'http://shop.example/',
            'আমার.বাংলা' => 'https://'.idn_to_ascii('আমার.বাংলা', IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46).'/', 'shop.example/শাড়ি' => 'https://shop.example/'.rawurlencode('শাড়ি'),
            'not a site' => null, 'shop' => null, 'mailto:me@shop.example' => null, 'shop.example:8080' => null] as $typed => $clean) {
            $this->assertSame($clean, StrangerSite::clean($typed), $typed);
        }
        foreach (['b.jpg' => 'https://shop.example/x/b.jpg', '/b.jpg' => 'https://shop.example/b.jpg', '//cdn.example/b.jpg' => 'https://cdn.example/b.jpg', '?p=2' => 'https://shop.example/x/a?p=2', 'data:image/png;base64,AA' => null, 'http://10.0.0.1/a' => null] as $link => $whole) {
            $this->assertSame($whole, StrangerSite::join('https://shop.example/x/a?q=1', $link), $link);
        }
    }
}
