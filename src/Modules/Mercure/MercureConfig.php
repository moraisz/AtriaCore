<?php

declare(strict_types=1);

namespace Atria\Modules\Mercure;

use InvalidArgumentException;
use RuntimeException;

/**
 * The checked options of config/mercure.php.
 *
 * The hub URL and the key are only checked when they are needed, so an application with Mercure
 * disabled can leave them empty.
 */
final readonly class MercureConfig
{
    private const MIN_KEY_BYTES = 32;

    /**
     * Checks only the TTL; the require methods check the hub URL and the key.
     *
     * @param string $hubUrl The address that browsers use: absolute or only a path.
     * @param string $subscribeJwtKey Signs the tokens of subscribers.
     * @param int $subscribeJwtTtl How long those tokens are valid, in seconds.
     * @param string $authorizationCookieDomain Domain of the cookie that carries the token.
     * @throws InvalidArgumentException When the TTL is less than 1.
     */
    public function __construct(
        public bool $enabled,
        public string $hubUrl,
        public string $subscribeJwtKey,
        public int $subscribeJwtTtl,
        public string $authorizationCookieDomain,
    ) {
        if ($this->subscribeJwtTtl < 1) {
            throw new InvalidArgumentException('Mercure subscribe JWT TTL must be greater than zero.');
        }
    }

    /**
     * Creates the configuration from the contents of config/mercure.php. Every option is required
     * and none is converted: the string "true" is not a boolean.
     *
     * @param array<string, mixed> $config
     * @throws InvalidArgumentException When an option is missing or has the wrong type.
     */
    public static function fromArray(array $config): self
    {
        return new self(
            self::boolValue($config, 'enabled'),
            self::stringValue($config, 'hub_url'),
            self::stringValue($config, 'subscribe_jwt_key'),
            self::intValue($config, 'subscribe_jwt_ttl'),
            trim(self::stringValue($config, 'authorization_cookie_domain')),
        );
    }

    /**
     * Fails when the application has Mercure turned off.
     *
     * @internal Called by MercureManager and MercurePublisher.
     * @throws RuntimeException When Mercure is disabled.
     */
    public function assertEnabled(): void
    {
        if (!$this->enabled) {
            throw new RuntimeException('Mercure is disabled.');
        }
    }

    /**
     * Returns the hub URL, never empty.
     *
     * @internal Called by MercureManager.
     * @throws RuntimeException When Mercure is disabled or the URL is empty.
     */
    public function requireHubUrl(): string
    {
        $this->assertEnabled();

        if ($this->hubUrl === '') {
            throw new RuntimeException('Mercure hub URL is required.');
        }

        return $this->hubUrl;
    }

    /**
     * Whoever knows the key can sign tokens for any topic, so a weak one is refused.
     * The error never contains the key.
     *
     * @internal Called by Config and MercureManager.
     */
    public function requireSubscribeJwtKey(): string
    {
        $this->assertEnabled();

        if (
            strlen($this->subscribeJwtKey) < self::MIN_KEY_BYTES
            || stripos($this->subscribeJwtKey, 'CHANGE-ME') !== false
        ) {
            throw new RuntimeException(sprintf(
                'Mercure subscribe JWT key must have at least %d bytes and must not be the CHANGE-ME placeholder. '
                . 'Generate one with: atria key:generate',
                self::MIN_KEY_BYTES,
            ));
        }

        return $this->subscribeJwtKey;
    }

    /** @param array<string, mixed> $config */
    private static function boolValue(array $config, string $key): bool
    {
        if (!is_bool($config[$key] ?? null)) {
            throw new InvalidArgumentException("Mercure config {$key} must be a boolean.");
        }

        return $config[$key];
    }

    /** @param array<string, mixed> $config */
    private static function stringValue(array $config, string $key): string
    {
        if (!is_string($config[$key] ?? null)) {
            throw new InvalidArgumentException("Mercure config {$key} must be a string.");
        }

        return $config[$key];
    }

    /** @param array<string, mixed> $config */
    private static function intValue(array $config, string $key): int
    {
        if (!is_int($config[$key] ?? null)) {
            throw new InvalidArgumentException("Mercure config {$key} must be an integer.");
        }

        return $config[$key];
    }
}
