<?php

declare(strict_types=1);

namespace Tests\Fixtures\config;

use Atria\Helpers\Env;

return [
    'redirect_guest_to' => Env::get('AUTH_REDIRECT_GUEST_TO', '/login'),
    'redirect_authenticated_to' => Env::get('AUTH_REDIRECT_AUTHENTICATED_TO', '/'),
    'cookies' => [
        'login' => Env::get('AUTH_LOGIN_COOKIE', 'login_token'),
        'secure' => Env::bool('AUTH_COOKIE_SECURE', true),
        'same_site' => Env::get('AUTH_COOKIE_SAME_SITE', 'Lax'),
    ],
];
