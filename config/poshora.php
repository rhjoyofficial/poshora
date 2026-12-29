<?php

return [
    // Free addresses look like name.SHOP_DOMAIN
    'shop_domain' => env('SHOP_DOMAIN', 'poshora.test'),

    // log = write messages to storage/logs/sms.log (local work only)
    'sms' => env('SMS_DRIVER', 'log'),
];
