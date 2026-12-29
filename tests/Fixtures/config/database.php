<?php

declare(strict_types=1);

namespace Tests\Fixtures\config;

use Atria\Helpers\Env;

return [
    'default' => Env::get('DB_CONNECTION', 'sqlite'),
    'connections' => [
        'sqlite' => [
            'driver' => 'sqlite',
            'database' => Env::get('DB_DATABASE', __DIR__ . '/../database/database.sqlite'),
            'prefix' => '',
        ],
        'pgsql' => [
            'driver' => 'pgsql',
            'host' => Env::get('DB_HOST', 'localhost'),
            'port' => Env::int('DB_PORT', 5432),
            'database' => Env::get('DB_DATABASE', 'myapp'),
            'username' => Env::get('DB_USERNAME', 'user'),
            'password' => Env::get('DB_PASSWORD', 'password'),
            'charset' => 'utf8',
            'prefix' => '',
            'schema' => 'public',
        ],
    ],
    'migrations_paths' => [__DIR__ . '/../app/Migrations'],
];
