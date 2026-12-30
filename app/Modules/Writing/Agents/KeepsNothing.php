<?php

namespace App\Modules\Writing\Agents;

use App\Modules\Writing\RealWriter;
use Laravel\Ai\Enums\Lab;

/** The texts and photos of a shop are not to be kept at the company. Said with every question, not in a setting. */
trait KeepsNothing
{
    /** @return array<string, mixed> */
    public function providerOptions(Lab|string $provider): array
    {
        return RealWriter::KEEPS_NOTHING[$provider instanceof Lab ? $provider->value : $provider] ?? [];
    }
}
