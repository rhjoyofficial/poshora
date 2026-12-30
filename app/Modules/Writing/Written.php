<?php

namespace App\Modules\Writing;

final readonly class Written
{
    /** @param  array<mixed>  $fields as they came, nothing is checked yet */
    public function __construct(public array $fields, public int $read = 0, public int $wrote = 0) {}

    public function text(string $field): string
    {
        return is_string($this->fields[$field] ?? null) ? $this->fields[$field] : '';
    }
}
