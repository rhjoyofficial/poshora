<?php

namespace Tests\Unit;

use App\Modules\Domains\OwnDomain;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class OwnDomainTest extends TestCase
{
    /** @return array<string, array{string, string, string|null, string}> */
    public static function good(): array
    {
        return [
            'bare' => ['amardokan.com', 'www.amardokan.com', 'amardokan.com', 'www'],
            'www' => ['www.amardokan.com', 'www.amardokan.com', 'amardokan.com', 'www'],
            'pasted link' => [' HTTPS://AmarDokan.com/shop?x=1#top ', 'www.amardokan.com', 'amardokan.com', 'www'],
            'dot at the end' => ['amardokan.com.', 'www.amardokan.com', 'amardokan.com', 'www'],
            'com.bd' => ['amardokan.com.bd', 'www.amardokan.com.bd', 'amardokan.com.bd', 'www'],
            'under com.bd' => ['shop.amardokan.com.bd', 'shop.amardokan.com.bd', null, 'shop'],
            'subdomain' => ['shop.amardokan.com', 'shop.amardokan.com', null, 'shop'],
            'deep' => ['a.b.amardokan.com', 'a.b.amardokan.com', null, 'a.b'],
            'bangla' => ['দোকান.বাংলা', 'www.xn--p5b7ah1gxc.xn--54b7fta0cc', 'xn--p5b7ah1gxc.xn--54b7fta0cc', 'www'],
            'one slash' => ['https:/amardokan.com', 'www.amardokan.com', 'amardokan.com', 'www'],
            'only slashes' => ['//amardokan.com/', 'www.amardokan.com', 'amardokan.com', 'www'],
            'my.id' => ['amardokan.my.id', 'www.amardokan.my.id', 'amardokan.my.id', 'www'],
            'short .bd' => ['ab.bd', 'www.ab.bd', 'ab.bd', 'www'],
        ];
    }

    #[DataProvider('good')]
    public function test_it_reads_what_people_type(string $typed, string $host, ?string $bare, string $label): void
    {
        $own = OwnDomain::read($typed);
        $this->assertNotNull($own);
        $this->assertSame([$host, $bare], [$own->host, $own->bare]);
        $this->assertSame($label, OwnDomain::label($own->host));
    }

    #[DataProvider('bad')]
    public function test_it_refuses(string $typed): void
    {
        $this->assertNull(OwnDomain::read($typed));
    }

    /** @return list<array{string}> */
    public static function bad(): array
    {
        return [
            [''], ['   '], ['dokan'], ['com.bd'], ['www.com.bd'], ['192.168.0.1'], ['127.0.0.1:80'], ['[::1]'], ['localhost'], ['shop.localhost'],
            ['shop.test'], ['a b.com'], ['-a.com'], ['a-.com'], ['a..com'], ['.com'], ['a_b.com'], ['user@a.com'], ['a.com:8080'], ["a.com\nb.com"],
            [str_repeat('a', 64).'.com'], [str_repeat('a', 57).'.com'], [str_repeat('a.', 130).'com'], ['*.a.com'],
        ];
    }

    public function test_our_own_names_are_refused(): void
    {
        config(['app.url' => 'https://app.poshora.shop', 'poshora.shop_domain' => 'poshora.shop', 'poshora.domains.target' => 'go.poshora.shop']);

        foreach (['poshora.shop', 'www.poshora.shop', 'app.poshora.shop', 'rongdhonu.poshora.shop', 'x.go.poshora.shop'] as $name) {
            $this->assertNull(OwnDomain::read($name), $name);
        }
        $this->assertNotNull(OwnDomain::read('notposhora.shop'));
    }
}
