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

    'retention' => [
        // Years to keep finished requests. null disables automatic pruning.
        'years' => 20,
    ],

];
