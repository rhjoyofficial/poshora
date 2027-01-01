<?php

namespace App\Modules\Names\Contracts;

use App\Modules\Names\Holder;
use App\Modules\Names\NameFailed;
use App\Modules\Names\Offer;
use Carbon\CarbonImmutable;

/**
 * The company where we buy names for our shops. Nothing here is renewed by itself: a new year
 * is bought only when the shop has paid it. Every call may throw a NameFailed.
 */
interface NameSeller
{
    /**
     * @param  list<string>  $names
     * @return array<string, Offer> only those that can be bought now
     *
     * @throws NameFailed
     */
    public function look(array $names): array;

    /**
     * The day until which we hold this name with them. Null only if they surely say that we do not.
     *
     * @throws NameFailed
     */
    public function held(string $name): ?CarbonImmutable;

    /**
     * For one year, without buying the next one by itself, and never for more than so many US cents.
     *
     * @throws NameFailed
     */
    public function buy(string $name, Holder $holder, int $most): CarbonImmutable;

    /** @throws NameFailed */
    public function renew(string $name, int $most): CarbonImmutable;

    /**
     * Sends www to the shop, and the bare name to our own server if there is one.
     *
     * @throws NameFailed
     */
    public function point(string $name, string $target, ?string $bareIp): void;

    /**
     * Opens the lock and gives the code with which the owner moves the name to another company.
     *
     * @throws NameFailed
     */
    public function code(string $name): string;
}
