<?php

namespace Tests\Unit;

use App\Modules\Domains\LookupFailed;
use App\Modules\Domains\Outside\SystemDns;
use PHPUnit\Framework\TestCase;

final class SystemDnsTest extends TestCase
{
    public function test_a_broken_server_name_counts_as_no_answer(): void
    {
        $this->expectException(LookupFailed::class);
        (new SystemDns)->addresses("ns1\0.example.com");
    }
}
