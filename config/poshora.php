<?php

return [
    // Free addresses look like name.SHOP_DOMAIN
    'shop_domain' => env('SHOP_DOMAIN', 'poshora.test'),

    'shops_per_person' => 10,

    // Addresses of our own proxy, comma separated. Empty means none is trusted.
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    // log = write messages to storage/logs/sms.log (local work only)
    'sms' => env('SMS_DRIVER', 'log'),
];
