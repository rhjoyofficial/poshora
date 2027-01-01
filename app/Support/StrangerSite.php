<?php

namespace App\Support;

use Closure;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Reads a page of a site that somebody else named. The address can be a trap that
 * points into our own network, so every step is checked here and nowhere else:
 * only public addresses, and the line goes to the very address that was checked.
 */
final class StrangerSite
{
    private const MOST_JUMPS = 4;

    private const MOST_RULES = 500;

    private const AGENT = 'ShopImport/1.0';

    /** @var array<string, list<string>|null> what a site asks programs to leave alone */
    private array $rules = [];

    /** @var array<string, float> */
    private array $last = [];

    private ?float $end = null;

    /** @param Closure(string): list<string> $lookUp gives the addresses of a name */
    public function __construct(private readonly Closure $lookUp, private readonly int $pause = 300) {}

    /** From then on nothing more is asked. A slow site can take its time, but not all of ours. */
    public function until(float $end): self
    {
        $this->end = $end;

        return $this;
    }

    /** @return list<string> */
    public static function addressesOf(string $host): array
    {
        $found = @dns_get_record("$host.", DNS_A | DNS_AAAA) ?: [];

        return array_values(array_filter(array_map(fn (array $row) => $row['ip'] ?? $row['ipv6'] ?? null, $found)));
    }

    /** What a person typed as the address of a site, or null if it cannot be one. */
    public static function clean(string $typed): ?string
    {
        $typed = trim($typed);
        $url = preg_match('#^[a-z][a-z0-9+.-]*:#i', $typed) === 1 && ! preg_match('#^[a-z0-9.-]+:\d#i', $typed) ? $typed : "https://$typed";
        $parts = self::parts($url);

        return $parts === null ? null : $parts['scheme'].'://'.$parts['host'].$parts['port_text'].$parts['path'];
    }

    /**
     * @param  int  $most  bytes
     *
     * @throws SiteFailed
     */
    public function get(string $url, int $most = 3_145_728, bool $polite = true): Page
    {
        for ($jump = 0; $jump <= self::MOST_JUMPS; $jump++) {
            $parts = self::parts($url) ?? throw new SiteFailed('address');
            if ($polite && ! $this->welcome($parts)) {
                throw new SiteFailed('unwelcome');
            }

            $answer = $this->ask($parts, $most);
            $to = $answer->header('Location');
            if (! in_array($answer->status(), [301, 302, 303, 307, 308], true) || $to === '') {
                return new Page(self::whole($parts), $answer->status(), $answer->body(), strtolower($answer->header('Content-Type')));
            }
            $url = self::join(self::whole($parts), $to) ?? throw new SiteFailed('address');
        }

        throw new SiteFailed('jumps');
    }

    /**
     * Works in a shop that its owner joined to ours, with the keys for it. Only in secret,
     * and never further than that address: a redirect would take the keys with it.
     *
     * @param  'GET'|'POST'|'PUT'|'DELETE'  $method
     * @param  array<string, mixed>|null  $body
     *
     * @throws SiteFailed
     */
    public function send(string $method, string $url, string $key, string $secret, ?array $body = null, int $most = 8_388_608): Page
    {
        $parts = self::parts($url);
        if ($parts === null || $parts['scheme'] !== 'https') {
            throw new SiteFailed('address');
        }
        $answer = $this->ask($parts, $most, $method, fn (PendingRequest $line) => $line->withBasicAuth($key, $secret)->acceptJson(), $body);
        if ($answer->status() >= 300 && $answer->status() < 400) {
            throw new SiteFailed('jumps');
        }
        // WordPress says here how many there are altogether.
        $total = $answer->header('X-WP-Total');

        return new Page(self::whole($parts), $answer->status(), $answer->body(), strtolower($answer->header('Content-Type')), preg_match('/^\d{1,9}$/D', $total) === 1 ? (int) $total : null);
    }

    /** The full address of a link found on a page. */
    public static function join(string $page, string $link): ?string
    {
        $link = trim($link);
        $from = self::parts($page);
        if ($from === null || $link === '') {
            return null;
        }
        $root = $from['scheme'].'://'.$from['host'].$from['port_text'];
        $path = explode('?', $from['path'], 2)[0];

        $whole = match (true) {
            preg_match('#^[a-z][a-z0-9+.-]*:#i', $link) === 1 => $link,
            str_starts_with($link, '//') => $from['scheme'].':'.$link,
            str_starts_with($link, '/') => $root.$link,
            str_starts_with($link, '?') => $root.$path.$link,
            default => $root.substr($path, 0, (int) strrpos($path, '/') + 1).$link,
        };

        return self::parts($whole) === null ? null : $whole;
    }

    public static function host(string $url): ?string
    {
        return self::parts($url)['host'] ?? null;
    }

    /** @return array{scheme: string, host: string, port: int, port_text: string, path: string}|null */
    private static function parts(string $url): ?array
    {
        // Programs do not agree on what such signs mean in an address.
        if (strlen($url) > 2000 || preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1) {
            return null;
        }
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $port = $parts['port'] ?? ($scheme === 'http' ? 80 : 443);
        if (! is_array($parts) || ! in_array($scheme, ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass'])
            || $port !== ($scheme === 'http' ? 80 : 443)) {
            return null;
        }

        $host = idn_to_ascii(rtrim($parts['host'] ?? '', '.'), IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
        // A real name with an ending of letters. So no bare number, in whatever way it is written.
        if ($host === false || strlen($host) > 253
            || preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?:[a-z]{2,63}|xn--[a-z0-9-]{2,59})$/D', $host) !== 1) {
            return null;
        }
        $path = ($parts['path'] ?? '/').(isset($parts['query']) ? '?'.$parts['query'] : '');
        // Bangla letters in an address travel as codes.
        $path = (string) preg_replace_callback('/[^\x21-\x7E]/', fn (array $sign) => rawurlencode($sign[0]), $path);

        return ['scheme' => $scheme, 'host' => $host, 'port' => $port, 'port_text' => '', 'path' => $path];
    }

    /** @param array{scheme: string, host: string, port: int, port_text: string, path: string} $parts */
    private static function whole(array $parts): string
    {
        return $parts['scheme'].'://'.$parts['host'].$parts['port_text'].$parts['path'];
    }

    /**
     * @param  array{scheme: string, host: string, port: int, port_text: string, path: string}  $parts
     * @param  (Closure(PendingRequest): PendingRequest)|null  $with
     * @param  array<string, mixed>|null  $body
     */
    private function ask(array $parts, int $most, string $method = 'GET', ?Closure $with = null, ?array $body = null): Response
    {
        $ips = ($this->lookUp)($parts['host']);
        if ($ips === []) {
            throw new SiteFailed('unknown');
        }
        // One bad address among good ones is enough: the next look-up could give that one.
        foreach ($ips as $ip) {
            self::isPublic($ip) || throw new SiteFailed('address');
        }
        $this->wait($parts['host']);
        $left = $this->end === null ? 20 : (int) floor($this->end - microtime(true));
        if ($left < 1) {
            throw new SiteFailed('time');
        }
        $ip = $ips[0];

        try {
            $line = Http::withUserAgent(self::AGENT)->connectTimeout(5)->timeout(min(20, $left))->withOptions([
                'allow_redirects' => false,
                'proxy' => '',
                // Packed answers are not opened, so a small one cannot grow in our memory.
                'decode_content' => false,
                'progress' => fn (int $whole, int $come): int => max($whole, $come) > $most ? 1 : 0,
                'protocols' => ['http', 'https'],
                'curl' => [CURLOPT_RESOLVE => [$parts['host'].':'.$parts['port'].':'.(str_contains($ip, ':') ? "[$ip]" : $ip)]],
            ]);
            $answer = ($with === null ? $line : $with($line))->send($method, self::whole($parts), $body === null ? [] : ['json' => $body]);
        } catch (ConnectionException|TransferException) {
            throw new SiteFailed('silent');
        }
        if (strlen($answer->body()) > $most) {
            throw new SiteFailed('silent');
        }

        return $answer;
    }

    public static function isPublic(string $ip): bool
    {
        $bytes = @inet_pton($ip);
        if ($bytes === false) {
            return false;
        }
        if (strlen($bytes) === 16) {
            $start = fn (string $hex): bool => str_starts_with(bin2hex($bytes), $hex);

            // Only the range that is given out to the world, without the parts that carry
            // an older address inside, are for tests or for papers.
            return (ord($bytes[0]) & 0xE0) === 0x20 && ! $start('2002') && ! $start('20010db8') && ! $start('3fff0')
                && ! (str_starts_with(bin2hex($bytes), '2001') && ord($bytes[2]) < 2);
        }

        $number = (int) ip2long($ip);
        foreach (['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24',
            '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/3'] as $range) {
            [$from, $bits] = explode('/', $range);
            if ($number >> (32 - (int) $bits) === (int) ip2long($from) >> (32 - (int) $bits)) {
                return false;
            }
        }

        return true;
    }

    /** One after the other, with a breath between: it is somebody's shop. */
    private function wait(string $host): void
    {
        $since = (microtime(true) - ($this->last[$host] ?? 0)) * 1000;
        if ($this->pause > $since) {
            usleep((int) (($this->pause - $since) * 1000));
        }
        $this->last[$host] = microtime(true);
    }

    /** @param array{scheme: string, host: string, port: int, port_text: string, path: string} $parts */
    private function welcome(array $parts): bool
    {
        $root = $parts['scheme'].'://'.$parts['host'];
        if (! array_key_exists($root, $this->rules)) {
            try {
                $page = $this->get("$root/robots.txt", 512_000, false);
                $this->rules[$root] = $page->status === 200 ? self::closed($page->body) : [];
            } catch (SiteFailed $e) {
                if (in_array($e->why, ['address', 'unknown', 'time'], true)) {
                    throw $e;
                }
                $this->rules[$root] = [];
            }
        }

        $longest = ['', true];
        foreach ($this->rules[$root] ?? [] as $rule) {
            [$open, $path] = [$rule[0] === '+', substr($rule, 1)];
            if (strlen($path) >= strlen($longest[0]) && self::fits($path, $parts['path'])) {
                $longest = [$path, strlen($path) === strlen($longest[0]) ? $longest[1] || $open : $open];
            }
        }

        return $longest[1];
    }

    /**
     * A rule may hold "*" for anything and "$" for the end. Looked up piece by piece and
     * never backwards, so a rule full of stars costs no more than a plain one.
     */
    private static function fits(string $rule, string $path): bool
    {
        $ends = str_ends_with($rule, '$');
        $pieces = explode('*', $ends ? substr($rule, 0, -1) : $rule);
        $first = array_shift($pieces);
        if (! str_starts_with($path, $first)) {
            return false;
        }
        $at = strlen($first);
        $last = $ends ? array_pop($pieces) : null;
        foreach ($pieces as $piece) {
            $found = strpos($path, $piece, $at);
            if ($found === false) {
                return false;
            }
            $at = $found + strlen($piece);
        }
        if (! $ends) {
            return true;
        }

        return $last === null ? $at === strlen($path) : strlen($path) - strlen($last) >= $at && str_ends_with($path, $last);
    }

    /** @return list<string> "+/path" may be read, "-/path" not */
    private static function closed(string $text): array
    {
        $rules = ['*' => [], 'us' => []];
        $for = [];
        $named = false;
        foreach (array_slice(preg_split('/\R/', $text) ?: [], 0, 2000) as $line) {
            [$key, $value] = array_pad(array_map('trim', explode(':', explode('#', $line, 2)[0], 2)), 2, '');
            $key = strtolower($key);
            if ($key === 'user-agent') {
                $for = $named ? $for : [];
                $named = true;
                $value === '*' && $for['*'] = true;
                $value !== '' && $value !== '*' && stripos(self::AGENT, $value) === 0 && $for['us'] = true;
            } elseif ($key === 'allow' || $key === 'disallow') {
                $named = false;
                foreach ($value !== '' && strlen($value) < 500 ? array_keys($for) : [] as $who) {
                    count($rules[$who]) < self::MOST_RULES && $rules[$who][] = ($key === 'allow' ? '+' : '-').$value;
                }
            }
        }

        return $rules['us'] === [] ? $rules['*'] : $rules['us'];
    }
}
