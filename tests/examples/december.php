<?php

/**
 * Twenty orders of one December, worked out by hand in a sheet before the program was written.
 * Money in poisha. An order: day sent, day it ended, how it ended, goods, discount, delivery, courier charge.
 */
return [
    'price' => ['saree' => 185000, 'kantha' => 370000, 'bag' => 48000, 'earring' => 25000],
    'bought' => [
        [1, 'saree', 10, 112000, 10000],
        [1, 'kantha', 5, 240000, 0],
        [1, 'bag', 7, 27000, 10000],
        [12, 'saree', 10, 120000, 6000],
    ],
    'orders' => [
        1 => [2, 4, 'delivered', ['saree' => 1], 0, 7000, 6000, 73000],
        2 => [2, 5, 'delivered', ['saree' => 2], 10000, 13000, 11000, 136000],
        3 => [3, 5, 'delivered', ['bag' => 1], 0, 7000, 6000, 20571],
        4 => [3, 6, 'returned', ['bag' => 2], 0, 13000, 11000, -11000],
        5 => [4, 6, 'delivered', ['kantha' => 1], 0, 13000, 13000, 130000],
        6 => [5, 7, 'delivered', ['saree' => 1, 'bag' => 1], 5000, 7000, 7000, 86571],
        7 => [5, 9, 'delivered', ['earring' => 2], 0, 7000, 6000, null],
        8 => [6, 9, 'returned', ['saree' => 1], 0, 7000, 6000, -6000],
        9 => [8, 10, 'delivered', ['bag' => 3], 14400, 7000, 6500, 44814],
        10 => [9, 12, 'delivered', ['kantha' => 1, 'saree' => 1], 0, 0, 13000, 189000],
        11 => [11, 13, 'delivered', ['saree' => 1], 0, 13000, null, null],
        12 => [13, 15, 'delivered', ['saree' => 3], 55500, 7000, 9000, 140962],
        13 => [14, 16, 'delivered', ['saree' => 1], 0, 7000, 6000, 67154],
        14 => [15, 18, 'returned', ['kantha' => 1], 0, 13000, 13000, -13000],
        15 => [17, 19, 'delivered', ['saree' => 2, 'kantha' => 1], 22000, 13000, 16000, 237308],
        16 => [18, 20, 'delivered', ['saree' => 1, 'earring' => 1], 0, 7000, 7000, null],
        17 => [20, 22, 'delivered', ['saree' => 1], 1, 7000, 6000, 67153],
        18 => [22, 24, 'delivered', ['saree' => 1], 0, 7000, 6000, 67154],
        19 => [24, null, 'sent', ['saree' => 1], 0, 7000, 6000, null],
        20 => [29, null, 'sent', ['kantha' => 1], 0, 13000, 13000, null],
    ],
    'costs' => [
        [5, 'ads', null, 300000],
        [18, 'ads', 'saree', 120000],
        [10, 'packing', null, 45000],
        [31, 'staff', null, 800000],
        [31, 'other', null, 12500],
    ],
    'month' => ['sales' => 3743099, 'goods' => 2377912, 'courier' => 105500, 'return_courier' => 30000, 'damaged' => 118846, 'ads' => 420000, 'packing' => 45000, 'staff' => 800000, 'other' => 12500, 'profit' => -166659, 'on_the_way' => 575000],
    'products' => [
        'saree' => ['pieces' => 13, 'back' => 1, 'sales' => 2384587, 'goods' => 1515768, 'courier' => 67891, 'ads' => 381449, 'left' => 419479],
        'kantha' => ['pieces' => 3, 'back' => 1, 'sales' => 1118500, 'goods' => 720000, 'courier' => 42667, 'ads' => 0, 'left' => 355833],
        'bag' => ['pieces' => 5, 'back' => 2, 'sales' => 240012, 'goods' => 142144, 'courier' => 24942, 'ads' => 38551, 'left' => 34375],
    ],
    'ads_left' => 0,
];
