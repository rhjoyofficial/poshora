<?php

namespace App\Modules\Names;

use RuntimeException;

/** The seller of names said no, or nothing that is sure. */
final class NameFailed extends RuntimeException
{
    /** With these it is sure that nothing was bought. */
    private const SURE = ['taken', 'dear', 'holder', 'left'];

    /** @param 'taken'|'dear'|'holder'|'left'|'unsure'|'ours' $why left = it was with us and is not any more, ours = a fault on our side with them, such as too little money there */
    public function __construct(public readonly string $why, string $detail = '')
    {
        parent::__construct("The seller of names: $why $detail");
    }

    public function sure(): bool
    {
        return in_array($this->why, self::SURE, true);
    }
}
