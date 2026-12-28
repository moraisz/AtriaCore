<?php

declare(strict_types=1);

namespace Atria\Modules\Auth;

final class AuthConfig
{
    public function __construct(
        public string $driver,
        public string $secret,
        public string $loginCookie,
        public bool $cookieSecure,
        public string $cookieSameSite,
        public string $redirectGuestTo,
        public string $redirectAuthenticatedTo,
        public string $usersTable,
        public int $attemptsPerEmail = 5,
        public int $attemptsPerIp = 50,
        public int $attemptsWindow = 900,
    ) {
        if (!in_array($this->driver, ['standard', 'custom', 'off'], true)) {
            throw new \InvalidArgumentException('Auth driver must be standard, custom, or off.');
        }

        if ($this->driver !== 'off' && $this->secret === '') {
            throw new \RuntimeException('Auth secret is required when auth is enabled.');
        }

        if ($this->loginCookie === '') {
            throw new \InvalidArgumentException('Auth login cookie name must be non-empty.');
        }

        if (!in_array($this->cookieSameSite, ['Lax', 'Strict', 'None'], true)) {
            throw new \InvalidArgumentException('Auth cookie same-site must be Lax, Strict, or None.');
        }

        if ($this->driver !== 'off' && $this->usersTable === '') {
            throw new \InvalidArgumentException('Auth users table name must be non-empty when auth is enabled.');
        }

        if (min($this->attemptsPerEmail, $this->attemptsPerIp, $this->attemptsWindow) < 1) {
            throw new \InvalidArgumentException('Auth attempt limits and their window must be whole numbers above zero.');
        }
    }

    public function isEnabled(): bool
    {
        return $this->driver !== 'off';
    }

    public function usesStandardMigrations(): bool
    {
        return $this->driver === 'standard';
    }
}
