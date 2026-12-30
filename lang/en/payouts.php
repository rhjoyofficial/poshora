<?php

return [
    'closed' => 'The payment is counted.',
    'turned' => 'The payment does not count any more. You can still read it here.',
    'removed' => 'The payment was removed.',
    'let_go' => 'Let go. It is counted as a cost of this order.',
    'file_missing' => 'Choose the file of the payment.',
    'courier_gone' => 'Choose a courier from the list.',
    'sheet_kind' => 'This file could not be read. Choose an Excel (.xlsx) or CSV file.',
    'sheet_large' => 'This file is too large. A payment can have up to 5,000 parcels and 5 MB.',
    'refused' => [
        'changed' => 'Something has changed since you opened this page. Look at the new numbers and try again.',
        'closed' => 'Somebody has already counted this payment. Open the page again.',
        'columns' => 'We need the parcel, and two of these three: collected, charge, paid.',
        'same_column' => 'One column can hold only one thing. Choose another one.',
        'unread' => 'Some amounts in the file are not numbers. Choose the right columns, or put the file right and choose it again.',
        'empty' => 'There is no parcel in this file.',
        'same_file' => 'This file is already here, in another payment of yours.',
        'same_reference' => 'A payment of this courier with this number is already here.',
    ],
    'claim' => [
        'head' => ':courier, payment :reference, :day. These parcels were not paid in full:',
        'missing' => ':code (order :number): not in the payment, BDT :amount due',
        'short' => ':code (order :number): BDT :due due, BDT :paid paid, BDT :amount short',
        'more' => 'and :count more parcels',
        'sum' => 'BDT :amount in all. Please check and pay.',
    ],
];
