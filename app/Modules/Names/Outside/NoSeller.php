<?php

namespace App\Modules\Names\Outside;

use App\Modules\Names\Contracts\NameSeller;
use App\Modules\Names\Holder;
use App\Modules\Names\NameFailed;
use Carbon\CarbonImmutable;

/** Names are not sold here. What was paid before waits, because nobody can say what became of it. */
final class NoSeller implements NameSeller
{
    public function look(array $names): array
    {
        throw new NameFailed('unsure', 'off');
    }

    public function held(string $name): ?CarbonImmutable
    {
        throw new NameFailed('unsure', 'off');
    }

    public function buy(string $name, Holder $holder, int $most): CarbonImmutable
    {
        throw new NameFailed('unsure', 'off');
    }

    public function renew(string $name, int $most): CarbonImmutable
    {
        throw new NameFailed('unsure', 'off');
    }

    public function point(string $name, string $target, ?string $bareIp): void
    {
        throw new NameFailed('unsure', 'off');
    }

    public function code(string $name): string
    {
        throw new NameFailed('unsure', 'off');
    }
}
