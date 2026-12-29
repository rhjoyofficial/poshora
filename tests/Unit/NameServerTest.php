<?php

namespace Tests\Unit;

use App\Modules\Domains\LookupFailed;
use App\Modules\Domains\Outside\NameServer;
use App\Modules\Domains\Outside\Reply;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Against a small name server in another process, over real UDP. */
final class NameServerTest extends TestCase
{
    private const HOST = 'www.amardokan.com';

    private const TARGET = "\x09rongdhonu\x02go\x07poshora\x03app\0";

    /** @param Closure(string $question): list<string> $reply packets to send back */
    private function ask(Closure $reply, float $wait = 1): Reply
    {
        $server = stream_socket_server('udp://127.0.0.1:0', $code, $why, STREAM_SERVER_BIND);
        $this->assertIsResource($server);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        $child = pcntl_fork();

        if ($child === 0) {
            $question = (string) stream_socket_recvfrom($server, 512, 0, $from);
            foreach ($reply($question) as $packet) {
                stream_socket_sendto($server, $packet, 0, $from);
            }
            posix_kill(posix_getpid(), SIGKILL);
        }

        try {
            return NameServer::cname('127.0.0.1', self::HOST, $port, $wait);
        } finally {
            pcntl_waitpid($child, $status);
            fclose($server);
        }
    }

    private static function answer(string $question, int $flags, string $records = '', int $count = 0): string
    {
        return substr($question, 0, 2).pack('n5', $flags, 1, $count, 0, 0).substr($question, 12).$records;
    }

    private static function record(int $type, string $data, string $owner = "\xC0\x0C"): string
    {
        return $owner.pack('nnNn', $type, 1, 300, strlen($data)).$data;
    }

    public function test_it_reads_where_the_name_points(): void
    {
        $this->assertSame('rongdhonu.go.poshora.app', $this->ask(fn ($q) => [self::answer($q, 0x8400, self::record(5, self::TARGET), 1)])->cname);
    }

    public function test_it_follows_a_jump_and_skips_other_records(): void
    {
        // "x" and then a jump to "amardokan.com" in the question.
        $records = self::record(16, "\x02hi").self::record(5, "\x01x\xC0\x10");
        $this->assertSame('x.amardokan.com', $this->ask(fn ($q) => [self::answer($q, 0x8400, $records, 2)])->cname);
    }

    public function test_no_record_and_no_such_name_are_answers(): void
    {
        $this->assertNull($this->ask(fn ($q) => [self::answer($q, 0x8400)])->cname);
        $this->assertNull($this->ask(fn ($q) => [self::answer($q, 0x8403)])->cname);
    }

    public function test_a_false_packet_before_the_real_one_is_ignored(): void
    {
        $this->assertSame('rongdhonu.go.poshora.app', $this->ask(fn ($q) => [
            "\0\0".substr(self::answer($q, 0x8400, self::record(5, "\x04evil\0"), 1), 2),
            self::answer($q, 0x8400, self::record(5, self::TARGET), 1),
        ])->cname);
    }

    public function test_a_server_further_up_names_the_ones_in_charge(): void
    {
        // Two name servers for "amardokan.com", which stands in the question.
        $records = self::record(2, "\x03ns1\x04host\0", "\xC0\x10").self::record(2, "\x03ns2\x04host\0", "\xC0\x10");
        $reply = $this->ask(fn ($q) => [substr($q, 0, 2).pack('n5', 0x8000, 1, 0, 2, 0).substr($q, 12).$records]);
        $this->assertSame(['amardokan.com', ['ns1.host', 'ns2.host']], [$reply->zone, $reply->servers]);
    }

    /** @return array<string, array{Closure(string): list<string>}> */
    public static function useless(): array
    {
        return [
            'from a cache' => [fn ($q) => [self::answer($q, 0x8000, self::record(5, self::TARGET), 1)]],
            'cut short' => [fn ($q) => [self::answer($q, 0x8600)]],
            'refused' => [fn ($q) => [self::answer($q, 0x8405)]],
            'half a record' => [fn ($q) => [self::answer($q, 0x8400, substr(self::record(5, self::TARGET), 0, 6), 1)]],
            'goes in a circle' => [fn ($q) => [self::answer($q, 0x8400, self::record(5, "\xC0\x2F", "\xC0\x23"), 1)]],
            'jumps behind the end' => [fn ($q) => [self::answer($q, 0x8400, self::record(5, self::TARGET, "\xFF\xFF"), 1)]],
            'half a server name' => [fn ($q) => [substr($q, 0, 2).pack('n5', 0x8000, 1, 0, 1, 0).substr($q, 12)."\xC0"]],
            'silence' => [fn ($q) => []],
        ];
    }

    /** @param Closure(string): list<string> $reply */
    #[DataProvider('useless')]
    public function test_anything_else_is_not_an_answer(Closure $reply): void
    {
        $this->expectException(LookupFailed::class);
        $this->ask($reply, 0.3);
    }
}
