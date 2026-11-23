<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default database connection
    |--------------------------------------------------------------------------
    |
    | Laravel 2 keeps its own tables (pipeline_runs, generated_scripts,
    | narration_*, pipeline_events, jobs, ...) in the default connection.
    | The "source" connection below is READ-ONLY and points at the shared
    | database holding the source records. By default it falls back to the
    | same DB_* credentials as the default connection (shared database);
    | set SOURCE_DB_* to split it onto a different server.
    |
    */

    'default' => env('DB_CONNECTION', 'mysql'),

    'connections' => [

        'mysql' => [
            'driver' => 'mysql',
            'host' => env('DB_HOST', '127.0.0.1'),
            'port' => env('DB_PORT', '3306'),
            'database' => env('DB_DATABASE', 'laravel2'),
            'username' => env('DB_USERNAME', 'root'),
            'password' => env('DB_PASSWORD', ''),
            'charset' => env('DB_CHARSET', 'utf8mb4'),
            'collation' => env('DB_COLLATION', 'utf8mb4_unicode_ci'),
            'prefix' => '',
            'strict' => true,
            'engine' => 'InnoDB',
        ],

        // Read-only window onto the shared source-records database.
        // Falls back to the default credentials when SOURCE_DB_* is empty.
        'source' => [
            'driver' => 'mysql',
            'host' => env('SOURCE_DB_HOST', env('DB_HOST', '127.0.0.1')),
            'port' => env('SOURCE_DB_PORT', env('DB_PORT', '3306')),
            'database' => env('SOURCE_DB_DATABASE', env('DB_DATABASE', 'laravel2')),
            'username' => env('SOURCE_DB_USERNAME', env('DB_USERNAME', 'root')),
            'password' => env('SOURCE_DB_PASSWORD', env('DB_PASSWORD', '')),
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'strict' => true,
            'engine' => 'InnoDB',
            'readonly' => true,
        ],

        'sqlite' => [
            'driver' => 'sqlite',
            'database' => env('DB_DATABASE', database_path('database.sqlite')),
            'prefix' => '',
            'foreign_key_constraints' => env('DB_FOREIGN_KEYS', true),
        ],

    ],

    'migrations' => [
        // The MySQL database is shared with the collector and the narration
        // manager: each app tracks its own migrations in its own table.
        'table' => env('DB_MIGRATIONS_TABLE', 'migrations_l2'),
        'database' => null,
    ],

    'redis' => [

        'client' => env('REDIS_CLIENT', 'phpredis'),

        'options' => [
            'cluster' => env('REDIS_CLUSTER', 'redis'),
            'prefix' => env('REDIS_PREFIX', 'laravel2_database_'),
        ],

        'default' => [
            'host' => env('REDIS_HOST', '127.0.0.1'),
            'password' => env('REDIS_PASSWORD', null),
            'port' => env('REDIS_PORT', '6379'),
            'database' => env('REDIS_DB', '0'),
        ],

    ],

];
