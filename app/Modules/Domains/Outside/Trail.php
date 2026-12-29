<?php

namespace App\Modules\Domains\Outside;

use App\Modules\Domains\LookupFailed;
use Closure;

/**
 * Finds the servers in charge of a name by asking from the top: the root says who
 * runs ".com", that says who runs "example.com", and those say where
 * "www.example.com" goes. A cache can name the old servers for days after a
 * domain is sold, so it is never asked who is in charge.
 */
final class Trail
{
    /** Four of the thirteen root servers (a, f, k, l). Their addresses are fixed. */
    private const ROOT = ['198.41.0.4', '192.5.5.241', '193.0.14.129', '199.7.83.42'];

    private const SERVERS = 4;

    private const STEPS = 8;

    /**
     * @param  Closure(string $server): list<string>  $addressesOf
     * @param  Closure(string $ip, string $host): Reply  $ask
     * @param  float  $seconds  no new question is asked after this
     */
    public function __construct(
        private readonly Closure $addressesOf,
        private readonly Closure $ask,
        private readonly float $seconds = 20,
    ) {}

    /**
     * @return string|null null if there is no record, or if the servers do not agree
     *
     * @throws LookupFailed
     */
    public function follow(string $host): ?string
    {
        $end = microtime(true) + $this->seconds;
        [$zone, $servers] = ['', self::ROOT];

        for ($step = 0; $step < self::STEPS; $step++) {
            $said = $this->askAll($servers, $host, $zone, $end);

            if ($said === []) {
                throw new LookupFailed("No name server answered for $host");
            }
            // Also when one gives an answer and another sends us on: an old server
            // alone must not choose the way.
            if (count($said) > 1) {
                return null;
            }

            $reply = reset($said);

            if ($reply->zone === null) {
                return $reply->cname;
            }

            [$zone, $servers] = [$reply->zone, $reply->servers];
        }

        throw new LookupFailed("Sent on too many times for $host");
    }

    /**
     * @param  list<string>  $servers
     * @return array<string, Reply> the different things they said
     */
    private function askAll(array $servers, string $host, string $zone, float $end): array
    {
        $said = [];

        foreach (array_slice($servers, 0, self::SERVERS) as $server) {
            if (microtime(true) > $end) {
                throw new LookupFailed("It took too long for $host");
            }

            try {
                $addresses = $zone === '' ? [$server] : ($this->addressesOf)($server);
                $ip = array_values(array_filter($addresses, self::isPublic(...)))[0] ?? null;
                $reply = $ip === null ? null : ($this->ask)($ip, $host);
            } catch (LookupFailed) {
                // One of them may be down. The others decide.
                continue;
            }

            if ($reply === null || ! self::isFurtherDown($reply, $zone, $host)) {
                continue;
            }

            $names = array_map(strtolower(...), $reply->servers);
            sort($names);
            $said[json_encode([$reply->cname, $reply->zone, $names], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE)] = $reply;

            // The root servers all hold the same list, so one of them is enough.
            if ($zone === '') {
                break;
            }
        }

        return $said;
    }

    /** An answer, or a step closer to the name. So the search cannot go round in a circle. */
    private static function isFurtherDown(Reply $reply, string $zone, string $host): bool
    {
        return $reply->zone === null
            || (($zone === '' || str_ends_with($reply->zone, ".$zone")) && str_ends_with(".$host", ".$reply->zone"));
    }

    /** The domain's owner chooses these servers. They must not lead into our own network. */
    private static function isPublic(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) !== false
            && (int) $ip < 224;
    }
}
