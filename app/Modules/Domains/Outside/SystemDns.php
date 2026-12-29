<?php

namespace App\Modules\Domains\Outside;

use App\Modules\Domains\Contracts\Dns;
use App\Modules\Domains\LookupFailed;

final class SystemDns implements Dns
{
    public function cname(string $host): ?string
    {
        $target = $this->ask($host, DNS_CNAME, 'target')[0] ?? null;

        return $target === null ? null : strtolower(rtrim($target, '.'));
    }

    public function settled(string $host): ?string
    {
        $said = [];

        foreach ($this->servers($host) as $ip) {
            try {
                $said[] = NameServer::cname($ip, $host);
            } catch (LookupFailed) {
                // One of them may be down. The others decide.
            }
        }

        if ($said === []) {
            throw new LookupFailed("No name server answered for $host");
        }

        return count(array_unique($said)) === 1 ? $said[0] : null;
    }

    public function addresses(string $host): array
    {
        return $this->ask($host, DNS_A, 'ip');
    }

    /**
     * One public address for each of the domain's name servers, four at most.
     *
     * @return list<string>
     */
    private function servers(string $host): array
    {
        for ($zone = $host, $names = []; $names === [] && str_contains($zone, '.'); $zone = explode('.', $zone, 2)[1]) {
            $names = $this->ask($zone, DNS_NS, 'target');
        }

        $ips = array_map(fn (string $name) => $this->addresses($name)[0] ?? '', array_slice($names, 0, 4));

        // The domain's owner chooses these names. They must not lead into our own network.
        return array_values(array_filter($ips, fn (string $ip) => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false));
    }

    /** @return list<string> */
    private function ask(string $host, int $type, string $field): array
    {
        // The dot at the end stops the system from trying its own search names.
        $rows = @dns_get_record("$host.", $type);

        if ($rows === false) {
            throw new LookupFailed("No answer for $host");
        }

        return array_values(array_filter(array_column($rows, $field), is_string(...)));
    }
}
