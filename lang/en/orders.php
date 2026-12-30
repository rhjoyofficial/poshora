<?php

return [
    'taken' => 'Order :number is saved.',
    'changed' => 'Order :number is changed.',
    'payment_saved' => 'The payment is written down.',
    'ask_sms' => ':shop: please pay the delivery charge of BDT :amount before we send order :number. Call this number to know how.',
    'moved' => [
        'new' => 'Order :number is new again.',
        'confirmed' => 'Order :number is confirmed. Its goods are kept aside.',
        'packed' => 'Order :number is packed.',
        'sent' => 'Order :number is with the courier.',
        'delivered' => 'Order :number has reached the buyer.',
        'returned' => 'Order :number came back.',
        'cancelled' => 'Order :number is cancelled.',
    ],
    'not_to_pack' => 'The order changed meanwhile and is no longer waiting to be packed.',
    'refused' => [
        'old_page' => 'The order changed after this page was opened, so nothing was done. Look at it as it is now and try again.',
        'step' => 'The order is no longer at this step.',
        'short' => 'Only :free of :what left. Lower the number, or correct the stock.',
        'advance' => 'Your rule asks this buyer for the delivery charge first.',
        'coupon' => 'The coupon is used up, so the order cannot come back at its old price. Write a new order.',
        'basket' => 'Something in the list is no longer sold. Please check it.',
        'changed' => 'A price has changed. Check the new total and save again.',
        'lowered' => 'This is more than the goods cost.',
        'delivery' => 'Write the delivery charge. It is not in the settings yet.',
        'paid' => 'The buyer has already paid more than this. Write the refund first.',
        'payment' => 'This does not fit. You cannot take more than is left to pay, or give back more than was paid.',
        'closed' => 'The shop is not taking orders now.',
        'busy' => 'Please try again in a moment.',
        'twice' => 'Order :number was already saved from this page, so nothing was saved now. If this is one more order, save again.',
    ],
];
