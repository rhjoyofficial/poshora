<?php

namespace App\Modules\Messages\Senders;

use App\Modules\Messages\Contracts\SmsSender;
use Illuminate\Support\Facades\Log;

/** For local work only. AppServiceProvider refuses it in production. */
final class LogSmsSender implements SmsSender
{
    public function send(string $phone, string $text): void
    {
        Log::channel('sms')->info("$phone $text");
    }
}
