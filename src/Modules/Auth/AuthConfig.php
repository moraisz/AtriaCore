<?php

declare(strict_types=1);

namespace Atria\Modules\Auth;

use InvalidArgumentException;

/** The checked options of config/auth.php, whose existence turns the Auth module on. */
final readonly class AuthConfig
{
    /**
     * Uses of a login are recorded at most this often, so shorter idle times cannot be measured.
     *
     * @internal Used by AuthManager.
     */
    public const int LAST_USE_INTERVAL_SECONDS = 300;

    private const int MIN_IDLE_SECONDS = 2 * self::LAST_USE_INTERVAL_SECONDS;

    /** Options that existed in 1.x, by section ('' for the first level) */
    private const array REMOVED_OPTIONS = [
        '' => ['driver', 'secret', 'tables', 'access_ttl', 'refresh_ttl'],
        'cookies' => ['access', 'refresh'],
    ];

    /**
     * Checks the options. The messages use the names of config/auth.php, except those about the
     * cookie.
     *
     * @param string $cookieSameSite Lax, Strict or None.
     * @param string $redirectGuestTo Where AuthMiddleware sends a browser without a login.
     * @param string $redirectAuthenticatedTo Where GuestMiddleware sends who has a login.
     * @param int $loginIdleSeconds Time without use after which a login ends.
     * @param int $loginMaxSeconds Time after which a login ends, even when used.
     * @param int $passwordMinLength In characters.
     * @param int $attemptsPerEmail Failed attempts allowed per email + IP in the window.
     * @param int $attemptsPerIp Failed attempts allowed per IP in the window.
     * @param int $attemptsWindow In seconds.
     * @throws InvalidArgumentException When a value is out of its limits.
     */
    public function __construct(
        public string $loginCookie = 'login_token',
        public bool $cookieSecure = true,
        public string $cookieSameSite = 'Lax',
        public string $redirectGuestTo = '/login',
        public string $redirectAuthenticatedTo = '/',
        public int $loginIdleSeconds = 7 * 86400,
        public int $loginMaxSeconds = 30 * 86400,
        public int $passwordMinLength = 12,
        public int $attemptsPerEmail = 5,
        public int $attemptsPerIp = 50,
        public int $attemptsWindow = 900,
    ) {
        if ($this->loginCookie === '') {
            throw new InvalidArgumentException('Auth login cookie name must be non-empty.');
        }

        if (!in_array($this->cookieSameSite, ['Lax', 'Strict', 'None'], true)) {
            throw new InvalidArgumentException('Auth cookie same-site must be Lax, Strict, or None.');
        }

        if ($this->loginIdleSeconds < self::MIN_IDLE_SECONDS) {
            throw new InvalidArgumentException(sprintf(
                'Auth config login.idle_seconds must be at least %d, because the last use is recorded every %d seconds.',
                self::MIN_IDLE_SECONDS,
                self::LAST_USE_INTERVAL_SECONDS,
            ));
        }

        if ($this->loginIdleSeconds > $this->loginMaxSeconds) {
            throw new InvalidArgumentException(
                'Auth config login.idle_seconds must not be greater than login.max_seconds.',
            );
        }

        if ($this->passwordMinLength < 1 || $this->passwordMinLength > PasswordRule::MAX_BYTES) {
            throw new InvalidArgumentException(
                'Auth config password.min_length must be from 1 to ' . PasswordRule::MAX_BYTES . '.',
            );
        }

        if (min($this->attemptsPerEmail, $this->attemptsPerIp, $this->attemptsWindow) < 1) {
            throw new InvalidArgumentException('Auth config attempts.per_email, per_ip and window must be above zero.');
        }
    }

    /**
     * Creates the configuration from the file. A cookie name, same-site or redirect that is not a
     * string is ignored, and takes its default.
     *
     * @param array<string, mixed> $config The contents of config/auth.php; every option has a default.
     * @throws InvalidArgumentException When an option is invalid or existed only in 1.x.
     */
    public static function fromArray(array $config): self
    {
        self::refuseRemovedOptions($config);

        $cookies = self::section($config, 'cookies');
        $login = self::section($config, 'login');
        $password = self::section($config, 'password');
        $attempts = self::section($config, 'attempts');
        $defaults = new self();

        return new self(
            loginCookie: is_string($cookies['login'] ?? null) ? $cookies['login'] : $defaults->loginCookie,
            cookieSecure: (bool) ($cookies['secure'] ?? $defaults->cookieSecure),
            cookieSameSite: is_string($cookies['same_site'] ?? null)
                ? ucfirst(strtolower($cookies['same_site']))
                : $defaults->cookieSameSite,
            redirectGuestTo: is_string($config['redirect_guest_to'] ?? null)
                ? $config['redirect_guest_to']
                : $defaults->redirectGuestTo,
            redirectAuthenticatedTo: is_string($config['redirect_authenticated_to'] ?? null)
                ? $config['redirect_authenticated_to']
                : $defaults->redirectAuthenticatedTo,
            loginIdleSeconds: self::intValue($login, 'login', 'idle_seconds', $defaults->loginIdleSeconds),
            loginMaxSeconds: self::intValue($login, 'login', 'max_seconds', $defaults->loginMaxSeconds),
            passwordMinLength: self::intValue($password, 'password', 'min_length', $defaults->passwordMinLength),
            attemptsPerEmail: self::intValue($attempts, 'attempts', 'per_email', $defaults->attemptsPerEmail),
            attemptsPerIp: self::intValue($attempts, 'attempts', 'per_ip', $defaults->attemptsPerIp),
            attemptsWindow: self::intValue($attempts, 'attempts', 'window', $defaults->attemptsWindow),
        );
    }

    /** @param array<string, mixed> $config */
    private static function refuseRemovedOptions(array $config): void
    {
        $found = [];

        foreach (self::REMOVED_OPTIONS as $section => $options) {
            $values = $section === '' ? $config : $config[$section] ?? null;

            foreach ($options as $option) {
                if (is_array($values) && array_key_exists($option, $values)) {
                    $found[] = $section === '' ? $option : "{$section}.{$option}";
                }
            }
        }

        if ($found !== []) {
            throw new InvalidArgumentException(sprintf(
                'config/auth.php has options from 1.x: %s. Remove them: auth is on whenever the file exists, '
                . 'needs no secret and always uses the users and logins tables. '
                . 'To run without auth, delete the file.',
                implode(', ', $found),
            ));
        }
    }

    /**
     * @param array<string, mixed> $config
     * @return array<mixed>
     */
    private static function section(array $config, string $name): array
    {
        $section = $config[$name] ?? [];

        if (!is_array($section)) {
            throw new InvalidArgumentException("Auth config {$name} must be an array.");
        }

        return $section;
    }

    /** @param array<mixed> $section */
    private static function intValue(array $section, string $name, string $key, int $default): int
    {
        $value = array_key_exists($key, $section) ? $section[$key] : $default;

        if (!is_int($value)) {
            throw new InvalidArgumentException("Auth config {$name}.{$key} must be an integer.");
        }

        return $value;
    }
}
