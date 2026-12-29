<?php

return [
    // Free addresses look like name.SHOP_DOMAIN
    'shop_domain' => env('SHOP_DOMAIN', 'poshora.test'),

    'domains' => [
        // Own domains point to slug.target. In Cloudflare this is a proxied
        // wildcard record that leads to the fallback origin.
        'target' => env('DOMAIN_TARGET', 'go.poshora.test'),
        // Our own server, which only forwards example.com to www.example.com.
        'bare_ip' => env('DOMAIN_BARE_IP'),
        // local = say yes to everything (local work only)
        'driver' => env('DOMAIN_DRIVER', 'local'),
    ],

    'shops_per_person' => 10,

    // Addresses of our own proxy, comma separated. Empty means none is trusted.
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    // log = write messages to storage/logs/sms.log (local work only)
    'sms' => env('SMS_DRIVER', 'log'),
];
