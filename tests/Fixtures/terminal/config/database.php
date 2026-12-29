<?php

declare(strict_types=1);

use Atria\Helpers\Env;

// SQLite file chosen by the test through ATRIA_TERMINAL_DB.
return [
    'default' => 'sqlite',
    'connections' => [
        'sqlite' => [
            'driver' => 'sqlite',
            'database' => Env::get('ATRIA_TERMINAL_DB', ':memory:'),
        ],
    ],
    'migrations_paths' => [__DIR__ . '/../migrations'],
];
