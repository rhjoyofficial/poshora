<?php

namespace App\Modules\Names\Outside;

use App\Modules\Domains\Contracts\Dns;

/** Local work only: names of the practice seller go where it sends them. All others are asked for in the real world. */
final class PracticeDns implements Dns
{
    public function __construct(private readonly Dns $real) {}

    public function cname(string $host): ?string
    {
        $name = str_starts_with($host, 'www.') ? substr($host, 4) : $host;
        $kept = PracticeSeller::kept($name);

        return $kept === null ? $this->real->cname($host) : ($name === $host ? null : $kept['target']);
    }

    public function settled(string $host): ?string
    {
        return PracticeSeller::kept(preg_replace('/^www\./', '', $host) ?? '') === null ? $this->real->settled($host) : $this->cname($host);
    }

    public function addresses(string $host): array
    {
        $kept = PracticeSeller::kept(preg_replace('/^www\./', '', $host) ?? '');

        return $kept === null ? $this->real->addresses($host) : ($kept['ip'] === null ? [] : [$kept['ip']]);
    }
}
