<?php

return [
    'asked' => 'We are packing your data. That can take some minutes.',
    'once_a_day' => 'You can take your data once a day.',
    'not_the_address' => 'Type :address to close the shop.',
    'back' => 'Your shop is back. Buyers see it once you open it.',
    'left_out' => ':count pictures did not fit into this file.',
    'read_me' => 'All data of :shop, as it was on :day.

orders.csv, products.csv and customers.csv open in Excel and Google Sheets. Amounts there are in taka.
The folder "all" has every list as we keep it, for a person or a program that moves you to another place. Amounts there are in poisha: 100 poisha are 1 taka.
The folder "photos" has your product photos. "private-photos" has pictures from buyers, parcels and the help chat.

Keys of couriers, bKash and ad accounts are not in here. You find them where you got them.
This file has names, phone numbers and addresses of your buyers. Keep it safe and send it to nobody who does not need it.',
    'heads' => [
        'orders' => [
            'number' => 'Order',
            'day' => 'Date',
            'state' => 'State',
            'name' => 'Name',
            'phone' => 'Mobile number',
            'phone2' => 'Second number',
            'address' => 'Address',
            'area' => 'Area',
            'goods' => 'Goods',
            'subtotal' => 'Goods, taka',
            'lowered' => 'Taken off, taka',
            'delivery' => 'Delivery, taka',
            'total' => 'Total, taka',
            'paid' => 'Paid before, taka',
            'parcel' => 'Parcel',
            'note' => 'Note',
        ],
        'products' => [
            'name' => 'Product',
            'one' => 'Choice 1',
            'two' => 'Choice 2',
            'category' => 'Category',
            'state' => 'State',
            'sku' => 'Code',
            'barcode' => 'Barcode',
            'price' => 'Price, taka',
            'offer' => 'Offer price, taka',
            'stock' => 'In stock',
            'held' => 'Held for orders',
            'cost' => 'Cost price, taka',
            'about' => 'Text',
        ],
        'customers' => [
            'name' => 'Name',
            'phone' => 'Mobile number',
            'orders' => 'Orders',
            'sum' => 'Received goods, taka',
            'last' => 'Last order',
        ],
    ],
];
