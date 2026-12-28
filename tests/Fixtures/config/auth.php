<?php

declare(strict_types=1);

namespace Tests\Fixtures\config;

use Atria\Helpers\EnvHelper;

return [
    'redirect_guest_to' => EnvHelper::env('AUTH_REDIRECT_GUEST_TO', '/login'),
    'redirect_authenticated_to' => EnvHelper::env('AUTH_REDIRECT_AUTHENTICATED_TO', '/'),
    'cookies' => [
        'login' => EnvHelper::env('AUTH_LOGIN_COOKIE', 'login_token'),
        'secure' => filter_var(EnvHelper::env('AUTH_COOKIE_SECURE', true), FILTER_VALIDATE_BOOL),
        'same_site' => EnvHelper::env('AUTH_COOKIE_SAME_SITE', 'Lax'),
    ],
];
