<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Queue
    |--------------------------------------------------------------------------
    |
    | The database driver keeps every pending pipeline job inside MySQL, so
    | pipeline state survives application restarts and no extra service
    | (Redis, SQS...) is required. Run `php artisan queue:work` to process.
    |
    */

    'default' => env('QUEUE_CONNECTION', 'database'),

    'connections' => [

        'database' => [
            'driver' => 'database',
            'connection' => env('DB_QUEUE_CONNECTION'),
            // L2-owned tables: the shared database also holds the collector's
            // and narration manager's queues, so names must not collide.
            'table' => env('DB_QUEUE_TABLE', 'l2_jobs'),
            'queue' => env('DB_QUEUE', 'default'),
            'retry_after' => (int) env('DB_QUEUE_RETRY_AFTER', 1800),
            // Never dispatch a job before the transaction that created its
            // input row (e.g. a pipeline_run) has been committed.
            'after_commit' => true,
        ],

        'sync' => [
            'driver' => 'sync',
        ],

    ],

    'batching' => [
        'database' => env('DB_CONNECTION', 'mysql'),
        'table' => env('DB_QUEUE_BATCHES_TABLE', 'l2_job_batches'),
    ],

    'failed' => [
        'driver' => env('FAILED_QUEUE_DRIVER', 'database'),
        'database' => env('DB_CONNECTION', 'mysql'),
        'table' => env('DB_QUEUE_FAILED_TABLE', 'l2_failed_jobs'),
    ],

];
