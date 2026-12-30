<?php

namespace App\Modules\Messages\Contracts;

use App\Modules\Messages\SmsRefused;

interface SmsSender
{
    /**
     * @throws SmsRefused if they said no. Any other fault means that it may have gone.
     */
    public function send(string $phone, string $text): void;
}
