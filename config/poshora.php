<?php

return [
    // Free addresses look like name.SHOP_DOMAIN
    'shop_domain' => env('SHOP_DOMAIN', 'poshora.test'),

    'watch' => [
        // Looks every minute at what stands still or waits for one of us, and sends an SMS. On for every live server.
        'on' => (bool) env('WATCH', false),
        // Our own people: phones with a comma between, and one mail address.
        'phones' => env('WATCH_PHONES', ''),
        'mail' => env('WATCH_MAIL', ''),
        // Asked every minute. A service outside calls us when that stops, because a dead server can not.
        'beat' => env('WATCH_BEAT', ''),
        // The folder in which server/backup.sh writes down what it has done. Empty: there is no backup here.
        'backup' => env('WATCH_BACKUP', ''),
        // From so many on it is a fault: errors within ten minutes, wrong sign-in codes of all people within an hour, percent of the disk.
        'errors' => (int) env('WATCH_ERRORS', 20),
        'wrong_codes' => (int) env('WATCH_WRONG_CODES', 200),
        'disk' => (int) env('WATCH_DISK', 80),
        // Percent of what Valkey may take. 0: not looked at.
        'memory' => (int) env('WATCH_MEMORY', 80),
    ],

    'domains' => [
        // Own domains point to slug.target. In Cloudflare this is a proxied
        // wildcard record that leads to the fallback origin.
        'target' => env('DOMAIN_TARGET', 'go.poshora.test'),
        // Our own server, which only forwards example.com to www.example.com.
        'bare_ip' => env('DOMAIN_BARE_IP'),
        // local = say yes to everything (local work only)
        'driver' => env('DOMAIN_DRIVER', 'local'),
    ],

    'names' => [
        // Where shops buy a name of their own. practice = a seller that exists only in this program (local work only), off = not offered
        'driver' => env('NAME_DRIVER', 'practice'),
    ],

    'couriers' => [
        // practice = a courier that exists only in this program (local work only), real = the true ones
        'driver' => env('COURIER_DRIVER', 'practice'),
        // Only couriers that were proved with a true parcel are offered: "steadfast,pathao".
        'on' => array_filter(explode(',', (string) env('COURIERS_ON', env('COURIER_DRIVER', 'practice') === 'practice' ? 'steadfast,pathao,redx' : ''))),
        'steadfast' => env('STEADFAST_ADDRESS', 'https://portal.packzy.com/api/v1'),
        'pathao' => env('PATHAO_ADDRESS', 'https://api-hermes.pathao.com'),
        'pathao_word' => env('PATHAO_WORD', ''),
        'redx' => env('REDX_ADDRESS', 'https://openapi.redx.com.bd/v1.0.0-beta'),
    ],

    'payouts' => [
        // Couriers keep a part of the cash they carry, on top of the delivery charge. Up to so many
        // of a hundred is taken as usual; more is shown to the seller. Not proved with a true payment yet.
        'cash_fee' => (int) env('PAYOUT_CASH_FEE', 1),
    ],

    'pay' => [
        // practice = a payment page of our own without money (local work only), real = the shops' own bKash merchant accounts, off = not offered
        'driver' => env('PAY_DRIVER', 'practice'),
        // The live address comes from bKash together with the keys of a merchant.
        'bkash' => env('BKASH_ADDRESS', ''),
    ],

    // Where shops pay their plan: our own merchant account, with the same driver. Without all four keys every shop is free.
    'bills' => [
        'keys' => [
            'username' => env('OUR_BKASH_USERNAME', ''), 'password' => env('OUR_BKASH_PASSWORD', ''),
            'app_key' => env('OUR_BKASH_APP_KEY', ''), 'app_secret' => env('OUR_BKASH_APP_SECRET', ''),
        ],
    ],

    // Stands on the bills.
    'company' => ['name' => env('COMPANY_NAME', 'Poshora'), 'address' => env('COMPANY_ADDRESS', '')],

    'pay_phones' => [
        // The small Android app that reads "money received" messages. Off until the app can be had.
        'on' => (bool) env('PAY_PHONES', false),
        'app' => env('PAY_PHONES_APP', ''),
        // Up to so many taka count by themselves, more is looked at by a person.
        'most' => (int) env('PAY_PHONES_MOST', 5000),
        // And so many taka of one shop within 24 hours, so that many small sums do not get around that.
        'most_a_day' => (int) env('PAY_PHONES_MOST_A_DAY', 50000),
    ],

    'inbox' => [
        // practice = nothing leaves this computer (local work only), real = Messenger and WhatsApp through our own Meta app, off = no inbox
        'driver' => env('INBOX_DRIVER', 'practice'),
        'address' => env('META_ADDRESS', 'https://graph.facebook.com/v27.0'),
        // The secret of our Meta app signs every message. Without it the door stays shut.
        'secret' => env('META_APP_SECRET', ''),
        // The word we type at Meta when the address is set up.
        'word' => env('META_HOOK_WORD', ''),
    ],
    'ads' => [
        // practice = nothing leaves this computer (local work only), real = the shops' own ad accounts
        'driver' => env('ADS_DRIVER', 'practice'),
        // Making ads in the account of the seller, always switched off. real only when Meta has approved our app for it.
        'make' => env('ADS_MAKE_DRIVER', 'off'),
        'meta' => env('META_ADDRESS', 'https://graph.facebook.com/v27.0'),
        'tiktok' => env('TIKTOK_ADDRESS', 'https://business-api.tiktok.com/open_api/v1.3'),
    ],

    'writer' => [
        // practice = a stand-in that costs nothing (local work only), real = the company below, off = no button
        'driver' => env('WRITER_DRIVER', 'off'),
        // The name of the company as the package knows it, and its model. The key has its own line for each company.
        'company' => env('WRITER_COMPANY'),
        'model' => env('WRITER_MODEL'),
    ],

    // Joining a WooCommerce shop of the same seller.
    'woo' => env('WOO_DRIVER', 'off'),

    'calls' => [
        // The telephone company with the numbers of the shops. practice = one that exists only in this program (local work only), off = no calls
        'driver' => env('CALLS_DRIVER', 'practice'),
    ],

    'signs' => [
        // Logos and backgrounds for ads that are drawn. practice = plain shapes that cost nothing (local work only), real = the company below, off = no button
        'driver' => env('SIGNS_DRIVER', 'off'),
        'company' => env('SIGNS_COMPANY'),
        'model' => env('SIGNS_MODEL'),
        // For four signs or two backgrounds. Four pictures cost more than four texts, so look at the bill of the company before this is set.
        'credits' => (int) env('SIGNS_CREDITS', 5),
    ],

    'design' => [
        // Credits a shop gets once, and the most that one wish in the chat can cost.
        'start' => (int) env('DESIGN_START_CREDITS', 300),
        'most' => (int) env('DESIGN_MOST_CREDITS', 6),
    ],

    // Small tools that a shop has made in the chat. Off: nobody sees one and none is made.
    'tools' => (bool) env('TOOLS_ON', true),

    // The hours in which we answer sellers, Dhaka time, 0 to 23. They stand on the help page.
    'help' => ['from' => (int) env('HELP_FROM', 10), 'to' => (int) env('HELP_TO', 20)],

    'shops_per_person' => 10,

    // Addresses of our own proxy, comma separated. Empty means none is trusted.
    'trusted_proxies' => env('TRUSTED_PROXIES'),

    // Sign-in SMS in one hour. "address" is high because mobile networks put many
    // people behind one address. "all" protects the SMS balance, and is twenty times
    // as high so that a few addresses cannot stop everybody else. "shop" is what one
    // shop may send its buyers in a day, counted in parts.
    'sms_limits' => ['address' => (int) env('SMS_PER_ADDRESS', 60), 'all' => (int) env('SMS_PER_HOUR', 1200), 'shop' => (int) env('SMS_PER_SHOP', 200), 'asks' => (int) env('SMS_ASKS_PER_SHOP', 50)],

    // log = write messages to storage/logs/sms.log (local work only)
    'sms' => env('SMS_DRIVER', 'log'),
];
