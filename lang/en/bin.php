<?php

return [
    'put' => ':name is in the bin. You can bring it back for :days days.',
    'back' => [
        'orders' => 'The order is back, as cancelled.',
        'products' => 'The product is back. Look it over and save to put it in the shop.',
        'pages' => 'The page is back and off. Use the switch to turn it on.',
    ],
    'gone' => 'Gone for good.',
    'stays' => 'It is out of the bin. Older accounts name it, so it stays on record, hidden.',
    'no' => [
        'old_page' => 'Somebody else changed this in the meantime. Open the page again.',
        'step' => 'Only a new or cancelled order can go in the bin.',
        'money' => 'This order has money or a parcel in the accounts, so it stays.',
        'stock' => 'There are still pieces in stock or in orders. Bring the stock to zero first.',
        'slug' => 'Another page has this address now. Change that one first.',
    ],
];
