<?php

namespace App\Modules\Messages\Contracts;

interface SmsSender
{
    public function send(string $phone, string $text): void;
}
