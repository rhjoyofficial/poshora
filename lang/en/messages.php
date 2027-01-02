<?php

return [
    'usual' => [
        'confirmed' => '{shop}: order {number} is confirmed. The courier will collect Tk {amount}.',
        'sent' => '{shop}: order {number} is on its way. Follow it here: {link}',
        'delivered' => '{shop}: order {number} has reached you, thank you. Tell us if anything is wrong.',
        'ask' => '{shop}: before we send order {number} please pay Tk {amount} ahead. Call to hear how: {phone}',
    ],
    'buyer' => 'customer',
    'sample_name' => 'Mahmuda Khatun',
    'why' => [
        'step' => 'This order is at another step now.',
        'told' => 'The buyer has this news already.',
        'stopped' => 'SMS is off for this number.',
        'no_code' => 'The parcel has no code yet.',
        'no_phone' => 'Buyers cannot see your phone number. Switch it on in Settings.',
        'link' => 'The text makes another link. Please change it.',
        'long' => 'The text is very long. Make it shorter.',
        'paying' => 'The buyer says the money is sent. Look if it came first.',
        'money' => 'Not enough money in your balance. Add some first.',
        'limit' => 'No SMS left for today. Send the rest tomorrow.',
    ],
    'started' => ':count SMS on the way.',
    'none_started' => 'No SMS was sent.',
    'saved' => 'Texts saved.',
    'turned_on' => 'This buyer can get SMS again.',
    'turned_off' => 'This buyer gets no more SMS.',
    'buyer_said_no' => 'The buyer switched it off. Only they can switch it on again.',
    'wrong' => [
        'place' => 'Only these can be filled in here: :places',
        'claim' => 'An SMS about an order cannot say that something heals, is guaranteed or was approved.',
        'link' => 'No other link can stand here. Use {link} for the link to the order. Leave a space after a full stop.',
    ],
];
