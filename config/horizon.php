<?php

// The workers of a live server. On a computer for work the plain ones of compose.yaml do.
return [
    'name' => env('HORIZON_NAME'),

    // Its pages are open to nobody: they show what is in the jobs. We look with "php artisan horizon:status",
    // and the watch in app/Modules/Watching tells us when something stands still.
    'domain' => 'closed.invalid',
    'path' => 'horizon',
    'middleware' => ['web'],

    'use' => 'default',
    'prefix' => env('HORIZON_PREFIX', 'horizon:'),

    'waits' => [],

    // Minutes. A job can hold the number of an order or a letter, so nothing is kept for long.
    'trim' => ['recent' => 10, 'pending' => 60, 'completed' => 5, 'recent_failed' => 60, 'failed' => 60, 'monitored' => 10],

    'silenced' => [],
    'silenced_tags' => [],
    'metrics' => ['trim_snapshots' => ['job' => 24, 'queue' => 24]],

    'fast_termination' => false,
    'memory_limit' => 128,

    'defaults' => [
        // An order first, then parcels and letters. Whoever has the longest row gets more hands.
        'orders' => [
            'connection' => 'redis', 'queue' => ['default', 'couriers', 'messages'],
            'balance' => 'auto', 'autoScalingStrategy' => 'time', 'minProcesses' => 1, 'maxProcesses' => (int) env('HORIZON_ORDERS', 8),
            'balanceMaxShift' => 1, 'balanceCooldown' => 3,
            // So long a worker that has to stop may still finish its job. The longest one here takes 300 seconds.
            // It has to stay under retry_after of the queue, or a second worker takes the same job.
            'maxTime' => 3600, 'maxJobs' => 1000, 'memory' => 256, 'tries' => 3, 'timeout' => 310, 'nice' => 0,
        ],
        // A wish in the design chat takes up to half a minute, and no order has to wait behind it.
        'wishes' => [
            'connection' => 'redis', 'queue' => ['wishes'],
            'balance' => 'simple', 'minProcesses' => 1, 'maxProcesses' => (int) env('HORIZON_WISHES', 3),
            'maxTime' => 3600, 'maxJobs' => 500, 'memory' => 256, 'tries' => 1, 'timeout' => 60, 'nice' => 5,
        ],
    ],

    // The same everywhere. Imports are not here: they wait in the database and have a worker of their own.
    'environments' => ['*' => ['orders' => [], 'wishes' => []]],
];
