<?php

namespace App\Modules\Domains\Outside;

use App\Modules\Domains\Contracts\Dns;
use App\Modules\Domains\LookupFailed;
use ValueError;

final class SystemDns implements Dns
{
    public function cname(string $host): ?string
    {
        $target = $this->ask($host, DNS_CNAME, 'target')[0] ?? null;

        return $target === null ? null : strtolower(rtrim($target, '.'));
    }

    public function settled(string $host): ?string
    {
        return (new Trail($this->addresses(...), NameServer::cname(...)))->follow($host);
    }

    public function addresses(string $host): array
    {
        return $this->ask($host, DNS_A, 'ip');
    }

    /** @return list<string> */
    private function ask(string $host, int $type, string $field): array
    {
        // The dot at the end stops the system from trying its own search names.
        try {
            $rows = @dns_get_record("$host.", $type);
        } catch (ValueError) {
            // A name from outside can hold signs that no name may have.
            $rows = false;
        }

        if ($rows === false) {
            throw new LookupFailed('No answer for '.addcslashes($host, "\0..\37\177..\377"));
        }

        return array_values(array_filter(array_column($rows, $field), is_string(...)));
    }
}
