<?php

namespace App\Modules\Messages;

use App\Modules\Orders\Models\Order;

/** The text one buyer would get now, or the reason why it cannot go. */
final readonly class Letter
{
    /** @param string|null $why step, told, stopped, no_code, no_phone, link or long */
    public function __construct(public Order $order, public string $text, public Parts $size, public ?string $why, public int $due = 0) {}
}
