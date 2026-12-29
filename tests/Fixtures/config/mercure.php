<?php

declare(strict_types=1);

namespace Tests\Fixtures\config;

use Atria\Helpers\Env;

return [
    'enabled' => Env::bool('MERCURE_ENABLED', true),
    'hub_url' => Env::get('MERCURE_HUB_URL', Env::get('MERCURE_PUBLIC_URL', '/.well-known/mercure')),
    'subscribe_jwt_key' => Env::get('MERCURE_SUBSCRIBER_JWT_KEY', Env::get('MERCURE_SUBSCRIBE_JWT_KEY', '')),
    'subscribe_jwt_ttl' => max(1, Env::int('MERCURE_SUBSCRIBE_JWT_TTL', 3600)),
    'authorization_cookie_domain' => Env::get('MERCURE_AUTHORIZATION_COOKIE_DOMAIN', ''),
];
