<?php

declare(strict_types=1);

use Atria\Helpers\EnvHelper;

// SQLite file chosen by the test through ATRIA_TERMINAL_DB.
return [
    'default' => 'sqlite',
    'connections' => [
        'sqlite' => [
            'driver' => 'sqlite',
            'database' => EnvHelper::env('ATRIA_TERMINAL_DB', ':memory:'),
        ],
    ],
    'migrations_paths' => [__DIR__ . '/../migrations'],
];
