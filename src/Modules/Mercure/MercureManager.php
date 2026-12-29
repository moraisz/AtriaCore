<?php

declare(strict_types=1);

namespace Atria\Modules\Mercure;

use Atria\Http\Request;

/**
 * What a page needs to subscribe to the Mercure hub: its URL and the tokens for private updates.
 * MercurePublisher sends the updates.
 *
 * Except for isEnabled(), every method throws a RuntimeException when Mercure is disabled.
 */
final readonly class MercureManager
{
    public function __construct(
        private MercureConfig $config,
    ) {}

    /** Whether config/mercure.php turns Mercure on. */
    public function isEnabled(): bool
    {
        return $this->config->enabled;
    }

    /**
     * The hub URL as in config/mercure.php.
     *
     * @throws \RuntimeException When it is empty or Mercure is disabled.
     */
    public function hubUrl(): string
    {
        return $this->config->requireHubUrl();
    }

    /**
     * The URL that an EventSource opens to receive the updates of the topics. It carries no token:
     * private updates also need the cookie of Response::mercureAuthorization().
     *
     * @param array<int, string>|string $topics
     * @throws \RuntimeException When the hub URL is empty or Mercure is disabled.
     */
    public function subscribeUrl(array|string $topics): string
    {
        $hubUrl = $this->hubUrl();
        $query = $this->buildTopicQuery(is_array($topics) ? $topics : [$topics]);

        return $hubUrl . (str_contains($hubUrl, '?') ? '&' : '?') . $query;
    }

    /**
     * The value of the Link header that tells clients where the hub is. Response::mercure() adds it.
     *
     * @throws \RuntimeException When the hub URL is empty or Mercure is disabled.
     */
    public function discoveryLink(): string
    {
        return '<' . $this->hubUrl() . '>; rel="mercure"';
    }

    /**
     * How long a subscriber's token is valid by default, in seconds.
     *
     * @throws \RuntimeException When Mercure is disabled.
     */
    public function subscribeJwtTtl(): int
    {
        $this->config->assertEnabled();

        return $this->config->subscribeJwtTtl;
    }

    /**
     * Creates a token that allows its bearer to receive the private updates of the topics. It cannot
     * be revoked: it is valid until it expires.
     *
     * @param array<int, string>|string $topics
     * @param int|null $ttl In seconds; the default is subscribeJwtTtl().
     * @throws \RuntimeException When Mercure is disabled or its key is weak.
     */
    public function subscribeToken(array|string $topics, ?int $ttl = null): string
    {
        $this->config->assertEnabled();
        $ttl ??= $this->subscribeJwtTtl();

        return JWT::encode([
            'mercure' => [
                'subscribe' => is_array($topics) ? $topics : [$topics],
            ],
            'exp' => time() + $ttl,
        ], $this->config->requireSubscribeJwtKey());
    }

    /**
     * The same as subscribeToken().
     *
     * @param array<int, string>|string $topics
     * @param int|null $ttl In seconds; the default is subscribeJwtTtl().
     * @throws \RuntimeException When Mercure is disabled or its key is weak.
     */
    public function authorizationToken(array|string $topics, ?int $ttl = null): string
    {
        return $this->subscribeToken($topics, $ttl);
    }

    /**
     * The path of the hub URL, or "/" without one, so the browser sends the cookie only to the hub.
     *
     * @internal Called by Response for the authorization cookie.
     */
    public function hubPath(): string
    {
        $path = parse_url($this->hubUrl(), PHP_URL_PATH);

        return is_string($path) && $path !== '' ? $path : '/';
    }

    /**
     * The domain of the cookie, as in config/mercure.php.
     *
     * @internal Called by Response for the authorization cookie.
     */
    public function authorizationCookieDomain(): string
    {
        $this->config->assertEnabled();

        return $this->config->authorizationCookieDomain;
    }

    /**
     * Whether the hub uses HTTPS. A hub URL without a scheme is on the application's own address, so
     * the request decides; without a request the answer is false.
     *
     * @internal Called by Response for the authorization cookie.
     */
    public function shouldUseSecureCookie(?Request $request = null): bool
    {
        $scheme = parse_url($this->hubUrl(), PHP_URL_SCHEME);

        if (!is_string($scheme) || $scheme === '') {
            return $request?->isSecure() ?? false;
        }

        return strtolower($scheme) === 'https';
    }

    /**
     * @param array<int, string> $topics
     */
    private function buildTopicQuery(array $topics): string
    {
        return implode('&', array_map(
            static fn(string $topic): string => 'topic=' . rawurlencode($topic),
            $topics,
        ));
    }

}
