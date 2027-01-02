<?php

namespace App\Modules\Watching;

/** Something that a person of ours has to know. */
final readonly class Fault
{
    /**
     * @param  string  $name  stays the same as long as it is the same fault
     * @param  string  $text  for an SMS: plain letters, and nothing about a buyer or a seller
     * @param  bool  $urgent  also at night
     */
    public function __construct(public string $name, public string $text, public bool $urgent = true) {}
}
