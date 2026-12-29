<?php

namespace App\Modules\Domains\Contracts;

/** The outside service that takes traffic for a seller's domain and makes its certificate. */
interface DomainHost
{
    /** Safe to call again: the same name gives the same id. */
    public function open(string $host): string;

    /** The id of a name that is open already, or null. */
    public function find(string $host): ?string;

    /** True once both the name and its certificate work, null if the service does not know this id. */
    public function isReady(string $id): ?bool;

    public function close(string $id): void;
}
