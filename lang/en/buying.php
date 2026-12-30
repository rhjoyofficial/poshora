<?php

return [
    'saved' => 'The purchase is saved and the stock went up',
    'undone' => 'The purchase is undone',
    'sent_back' => 'Written down. The stock went down',
    'paid' => 'The payment is saved',
    'due_saved' => 'The due is saved',
    'day_wrong' => 'Choose a day up to today, not older than two years.',
    'no_goods' => 'Add at least one product.',
    'goods_gone' => 'One of these products is not there any more. Take it out and add it again.',
    'supplier_gone' => 'This supplier is not there any more.',
    'how_missing' => 'Choose how you paid.',
    'why_missing' => 'Write a short reason.',
    'name_taken' => 'You already have a supplier with this name.',
    'nothing_back' => 'Write how many go back.',
    'supplier_name' => 'Write the name of the supplier.',
    'transport_lost' => 'Transport of goods that were sent back',
    'refused' => [
        'twice' => 'This form was already saved a moment ago, with other numbers. Look at it in the list before you write it again.',
        'early' => 'They cannot go back before the day they came.',
        'short' => ':name: not enough free pieces are in the stock. Some are sold or kept for orders.',
        'undone' => 'This purchase was already undone.',
        'part' => 'Some of these goods were already sent back, so the whole purchase cannot be undone. Send the others back too.',
        'changed' => 'Something was sent back since this page was opened, so nothing was saved. Open the page again.',
        'pieces' => ':name: more pieces than were bought.',
        'paid' => 'You paid more than the total. Write a payment with the supplier instead.',
    ],
];
