<?php

return [
    'required' => ':attribute লিখুন।',
    'string' => ':attribute ঠিক নেই।',
    'in' => ':attribute ঠিক নেই।',
    'array' => ':attribute ঠিক নেই।',
    'present' => ':attribute ঠিক নেই।',
    'min' => ['numeric' => ':attribute ঠিক নেই।', 'array' => ':attribute লিখুন।', 'string' => ':attribute কমপক্ষে :min অক্ষরের হতে হবে।'],
    'max' => ['file' => 'ছবিটা বেশি বড়। ছোট করে দিন।', 'numeric' => ':attribute ঠিক নেই।', 'string' => ':attribute :max অক্ষরের বেশি হবে না।', 'array' => ':attribute বেশি হয়ে গেছে।'],
    'integer' => ':attribute ঠিক নেই।',
    'distinct' => ':attribute দুইবার আছে।',
    'list' => ':attribute ঠিক নেই।',
    'boolean' => ':attribute ঠিক নেই।',
    'regex' => ':attribute ঠিক নেই।',
    'file' => ':attribute ঠিক নেই।',
    'uploaded' => 'ছবিটা পাঠানো গেল না। আরেকবার চেষ্টা করুন।',
    'required_with' => ':attribute লিখুন।',
    'attributes' => [
        'name' => 'নাম', 'phone' => 'মোবাইল নম্বর', 'code' => 'কোড', 'slug' => 'ঠিকানা', 'role' => 'দায়িত্ব', 'on' => 'কাজের তালিকা',
        'description' => 'বিবরণ', 'category' => 'ধরন', 'option1_name' => 'কী বদলায়', 'option2_name' => 'কী বদলায়', 'variants' => 'সাইজ বা রঙ',
        'variants.*.price' => 'দাম', 'variants.*.offer_price' => 'অফারের দাম', 'variants.*.cost' => 'কেনা দাম', 'variants.*.stock' => 'স্টক', 'variants.*.sku' => 'কোড',
        'variants.*.option1' => 'এটা', 'variants.*.option2' => 'এটা', 'photos' => 'ছবি', 'files' => 'ছবি', 'files.*' => 'ছবি', 'found' => 'সংখ্যা', 'low_at' => 'সংখ্যা',
    ],
];
