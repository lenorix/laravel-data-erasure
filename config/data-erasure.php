<?php

// config for Lenorix/LaravelDataErasure
return [

    'database' => [
        // null uses Laravel's default connection to store the erasure requests.
        // It never identifies where the data to erase lives.
        'connection' => null,
        'table' => 'erasure_requests',
    ],

    'journal' => [
        'enabled' => true,

        // Absolute path of the journal file, on the local filesystem of this machine.
        'path' => storage_path('erasure/erasure-log.jsonl'),

        'fsync' => true,
    ],

    'defaults' => [
        // Days between registering a request (or a batch) and its effective date when none
        // is given. It is the window to cancel. 0 makes requests effective immediately.
        'effective_delay_days' => 7,
    ],

    'execution' => [
        // Seconds a request stays locked while it is executed. It must be longer than the
        // slowest strategy or listener: if the lock expires meanwhile, a cancellation can slip in.
        'lock_seconds' => 120,
    ],

    'batches' => [
        // A batch can be cancelled only until this many seconds before its effective
        // date, which leaves the executor no chance to start it while it is cancelled.
        'cancel_margin_seconds' => 5,
    ],

    'retention' => [
        // Years to keep finished requests. null disables automatic pruning.
        'years' => 20,
    ],

];
