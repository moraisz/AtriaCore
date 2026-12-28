<?php

declare(strict_types=1);

namespace Tests\Fixtures\config;

use Atria\Helpers\EnvHelper;

return [
    'worker_mode' => EnvHelper::env('WORKER_MODE', true),
    'early_hints' => [
        'enabled' => EnvHelper::env('EARLY_HINTS', false),
        'assets' => [],
    ],
    'max_requests' => EnvHelper::env('MAX_REQUESTS', 1000),
];
