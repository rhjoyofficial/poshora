<?php

return [
    'required' => 'Fill in :attribute.',
    'string' => 'Check :attribute.',
    'in' => 'Check :attribute.',
    'array' => 'Check :attribute.',
    'present' => 'Check :attribute.',
    'min' => ['numeric' => 'Check :attribute.', 'array' => 'Fill in :attribute.', 'string' => 'Write at least :min letters for :attribute.'],
    'max' => ['file' => 'This photo is too big. Make it smaller.', 'numeric' => 'Check :attribute.', 'string' => 'Write at most :max letters for :attribute.', 'array' => 'There are too many: :attribute.'],
    'integer' => 'Check :attribute.',
    'distinct' => 'This is here twice: :attribute.',
    'list' => 'Check :attribute.',
    'boolean' => 'Check :attribute.',
    'regex' => 'Check :attribute.',
    'file' => 'Check :attribute.',
    'uploaded' => 'The photo could not be sent. Try again.',
    'required_with' => 'Fill in :attribute.',
    'attributes' => [
        'name' => 'the name', 'phone' => 'the mobile number', 'code' => 'the code', 'slug' => 'the address', 'role' => 'the job', 'on' => 'the list of tasks',
        'description' => 'the description', 'category' => 'the category', 'option1_name' => 'what changes', 'option2_name' => 'what changes', 'variants' => 'sizes or colours',
        'variants.*.price' => 'the price', 'variants.*.offer_price' => 'the offer price', 'variants.*.cost' => 'the cost', 'variants.*.stock' => 'the stock', 'variants.*.sku' => 'the code',
        'variants.*.option1' => 'this', 'variants.*.option2' => 'this', 'photos' => 'photos', 'files' => 'photos', 'files.*' => 'the photo', 'found' => 'the number', 'low_at' => 'the number',
    ],
];
