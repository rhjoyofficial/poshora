<?php

namespace Tests\Unit;

use App\Modules\Domains\LookupFailed;
use App\Modules\Domains\Outside\Reply;
use App\Modules\Domains\Outside\Trail;
use PHPUnit\Framework\TestCase;

/** A sold domain: ".com" already names the new servers, the old ones still answer. */
final class TrailTest extends TestCase
{
    private const ROOT = '198.41.0.4';

    /** @var array<string, string> server => address */
    private array $addresses = ['top' => '8.1.1.1', 'old' => '8.1.1.2', 'new1' => '8.1.1.3', 'new2' => '8.1.1.4'];

    /** @var array<string, Reply|null> address => what it says, null for silence */
    private array $says = [];

    /** @var list<string> */
    private array $asked = [];

    protected function setUp(): void
    {
        $this->says = [
            self::ROOT => new Reply(null, 'com', ['top']),
            '8.1.1.1' => new Reply(null, 'sold.com', ['new1', 'new2']),
            '8.1.1.2' => new Reply('shop-a.go'), '8.1.1.3' => new Reply('shop-b.go'), '8.1.1.4' => new Reply('shop-b.go'),
        ];
    }

    private function follow(string $host = 'www.sold.com', float $seconds = 20): ?string
    {
        return (new Trail(
            fn (string $server) => isset($this->addresses[$server]) ? [$this->addresses[$server]] : throw new LookupFailed,
            function (string $ip): Reply {
                $this->asked[] = $ip;

                return $this->says[$ip] ?? throw new LookupFailed;
            },
            $seconds,
        ))->follow($host);
    }

    public function test_the_new_servers_are_asked_and_never_the_old_ones(): void
    {
        $this->assertSame('shop-b.go', $this->follow());
        $this->assertSame([self::ROOT, '8.1.1.1', '8.1.1.3', '8.1.1.4'], $this->asked);
    }

    public function test_servers_that_disagree_settle_nothing(): void
    {
        $this->says['8.1.1.4'] = new Reply('shop-a.go');
        $this->assertNull($this->follow());
        $this->says['8.1.1.4'] = new Reply(null);
        $this->assertNull($this->follow());
    }

    public function test_one_server_alone_cannot_send_us_somewhere_else(): void
    {
        $this->addresses['evil'] = '8.6.6.6';
        $this->says['8.6.6.6'] = new Reply('shop-a.go');

        foreach (['8.1.1.3', '8.1.1.4'] as $one) {
            $before = $this->says[$one];
            $this->says[$one] = new Reply(null, 'www.sold.com', ['evil']);
            $this->assertNull($this->follow(), 'one answers, the other sends us on');
            $this->says[$one] = $before;
        }
        $this->says['8.1.1.3'] = new Reply(null, 'www.sold.com', ['new1']);
        $this->says['8.1.1.4'] = new Reply(null, 'www.sold.com', ['evil']);
        $this->assertNull($this->follow(), 'they send us to different places');
        $this->assertNotContains('8.6.6.6', $this->asked);

        $this->says['8.1.1.3'] = new Reply(null, 'www.sold.com', ['evil', 'old']);
        $this->says['8.1.1.4'] = new Reply(null, 'www.sold.com', ['OLD', 'evil']);
        $this->assertSame('shop-a.go', $this->follow(), 'the same list in another order is the same');
    }

    public function test_one_bad_server_does_not_spoil_the_others(): void
    {
        $this->says['8.1.1.3'] = null;
        $this->assertSame('shop-b.go', $this->follow());
        unset($this->addresses['new1']);
        $this->assertSame('shop-b.go', $this->follow());
    }

    public function test_servers_inside_our_network_are_never_asked(): void
    {
        foreach (['10.0.0.5', '127.0.0.1', '172.18.0.2', '169.254.169.254', '224.0.0.1', '255.255.255.255', '100.64.0.1'] as $inside) {
            $this->addresses['new1'] = $inside;
            $this->follow();
            $this->assertNotContains($inside, $this->asked);
        }
    }

    public function test_being_sent_up_or_in_a_circle_is_no_answer(): void
    {
        foreach (['com', 'sold.com', 'other.com', 'old.com'] as $zone) {
            $this->says['8.1.1.3'] = $this->says['8.1.1.4'] = new Reply(null, $zone, ['old']);
            try {
                $this->follow();
                $this->fail($zone);
            } catch (LookupFailed) {
                $this->assertNotContains('8.1.1.2', $this->asked);
            }
        }
    }

    public function test_silence_and_lost_time_are_failures_not_answers(): void
    {
        $this->expectException(LookupFailed::class);
        $this->follow(seconds: -1);
    }

    public function test_nobody_answers(): void
    {
        $this->says['8.1.1.3'] = $this->says['8.1.1.4'] = null;
        $this->expectException(LookupFailed::class);
        $this->follow();
    }
}
