<?php

declare(strict_types=1);

namespace Tests\Fixtures\config;

use Atria\Helpers\Env;

return [
    'worker_mode' => Env::bool('WORKER_MODE', true),
    'early_hints' => [
        'enabled' => Env::bool('EARLY_HINTS', false),
        'assets' => [],
    ],
    'max_requests' => Env::int('MAX_REQUESTS', 1000),
];
