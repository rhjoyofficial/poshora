<?php

return [
    'required' => ':attribute লিখুন।',
    'string' => ':attribute ঠিক নেই।',
    'in' => ':attribute ঠিক নেই।',
    'array' => ':attribute ঠিক নেই।',
    'present' => ':attribute ঠিক নেই।',
    'min' => ['string' => ':attribute কমপক্ষে :min অক্ষরের হতে হবে।'],
    'max' => ['string' => ':attribute :max অক্ষরের বেশি হবে না।', 'array' => ':attribute বেশি হয়ে গেছে।'],
    'attributes' => [
        'name' => 'নাম', 'phone' => 'মোবাইল নম্বর', 'code' => 'কোড', 'slug' => 'ঠিকানা', 'role' => 'দায়িত্ব', 'on' => 'কাজের তালিকা',
    ],
];
