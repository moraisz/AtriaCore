<?php

declare(strict_types=1);

namespace Atria\Http;

use Atria\Modules\Mercure\MercureManager;

/**
 * The HTTP response. The methods only prepare it, and the framework sends it after the route returns.
 *
 * Header names are case-sensitive here: write each one always the same way.
 */
final class Response
{
    private int $statusCode = 200;
    /** @var array<string, string> */
    private array $headers = [];
    /** @var array<int, string> */
    private array $cookies = [];
    private string $content = '';
    private bool $sent = false;
    private ?Request $requestContext = null;
    private ?MercureManager $mercureManager = null;

    private const STATUS_TEXTS = [
        200 => 'OK',
        201 => 'Created',
        204 => 'No Content',
        400 => 'Bad Request',
        401 => 'Unauthorized',
        403 => 'Forbidden',
        404 => 'Not Found',
        422 => 'Unprocessable Entity',
        429 => 'Too Many Requests',
        500 => 'Internal Server Error',
    ];

    /** Sets the HTTP status. The code is not validated. */
    public function setStatusCode(int $code): self
    {
        $this->statusCode = $code;
        return $this;
    }

    /** The HTTP status, 200 unless it was changed. */
    public function getStatusCode(): int
    {
        return $this->statusCode;
    }

    /**
     * Gives the request, which decides whether the Mercure cookie is Secure when the hub URL has no
     * scheme.
     *
     * @internal Called by Router when it creates the response.
     */
    public function setRequestContext(Request $request): self
    {
        $this->requestContext = $request;

        return $this;
    }

    /**
     * Gives the service that the Mercure methods of the response use.
     *
     * @internal Called by Router when it creates the response.
     */
    public function setMercureManager(MercureManager $mercureManager): self
    {
        $this->mercureManager = $mercureManager;

        return $this;
    }

    /** Sets a header, replacing the value it had. For cookies use setCookie(), which allows several. */
    public function setHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;
        return $this;
    }

    /** Adds a value to the end of a header, after the separator, or sets the header when it has none. */
    public function appendHeader(string $name, string $value, string $separator = ', '): self
    {
        if (isset($this->headers[$name]) && $this->headers[$name] !== '') {
            $this->headers[$name] .= $separator . $value;

            return $this;
        }

        return $this->setHeader($name, $value);
    }

    /** The value of a header set in this response, or null. Cookies are not included. */
    public function getHeader(string $name): ?string
    {
        return $this->headers[$name] ?? null;
    }

    /**
     * The headers set in this response, by name. Cookies are not included.
     *
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    /** Replaces the body, without changing the Content-Type. */
    public function setContent(string $content): self
    {
        $this->content = $content;
        return $this;
    }

    /** The body as it will be sent. */
    public function getContent(): string
    {
        return $this->content;
    }

    /**
     * Adds a cookie. The name and the value are percent-encoded; the other arguments are not.
     * Calling it again with the same name adds another Set-Cookie header.
     *
     * @param int $expires Unix timestamp in seconds; 0 keeps the cookie until the browser closes.
     * @param bool $secure Sends the cookie only over HTTPS. Off by default, also on HTTPS requests.
     * @param string $sameSite Strict, Lax or None; an empty string leaves the attribute out.
     */
    public function setCookie(
        string $name,
        string $value,
        int $expires = 0,
        string $path = '/',
        string $domain = '',
        bool $secure = false,
        bool $httpOnly = true,
        string $sameSite = 'Lax',
    ): self {
        $cookie = rawurlencode($name) . '=' . rawurlencode($value);

        if ($expires !== 0) {
            $cookie .= '; Expires=' . gmdate('D, d M Y H:i:s T', $expires);
        }

        if ($path !== '') {
            $cookie .= '; Path=' . $path;
        }

        if ($domain !== '') {
            $cookie .= '; Domain=' . $domain;
        }

        if ($secure) {
            $cookie .= '; Secure';
        }

        if ($httpOnly) {
            $cookie .= '; HttpOnly';
        }

        if ($sameSite !== '') {
            $cookie .= '; SameSite=' . $sameSite;
        }

        $this->cookies[] = $cookie;

        return $this;
    }

    /**
     * The values of the Set-Cookie headers, in the order the cookies were added.
     *
     * @return array<int, string>
     */
    public function getCookies(): array
    {
        return $this->cookies;
    }

    /**
     * Makes the data the body, encoded as JSON, and sets the Content-Type. Without a status, the
     * current one stays. Data that cannot be encoded gives an empty body, not an error.
     *
     * @param array<mixed>|object|null $data
     */
    public function json(array|object|null $data, ?int $statusCode = null): self
    {
        if ($statusCode !== null) {
            $this->setStatusCode($statusCode);
        }

        $this->setHeader('Content-Type', 'application/json');
        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->setContent($encoded !== false ? $encoded : '');

        return $this;
    }

    /**
     * Makes the HTML the body, without escaping it, and sets the Content-Type. Without a status, the
     * current one stays.
     */
    public function html(string $html, ?int $statusCode = null): self
    {
        if ($statusCode !== null) {
            $this->setStatusCode($statusCode);
        }

        $this->setHeader('Content-Type', 'text/html; charset=utf-8');
        $this->setContent($html);

        return $this;
    }

    /**
     * Sends the client to another URL, with status 302 unless another is given. The URL is not
     * checked: one that comes from the user can lead to another site.
     */
    public function redirect(string $url, ?int $statusCode = null): self
    {
        $this->setHeader('Location', $url);
        $this->setStatusCode($statusCode ?? 302);

        return $this;
    }

    /**
     * Makes the text the body and sets the Content-Type to plain text. Without a status, the current
     * one stays.
     */
    public function text(string $text, ?int $statusCode = null): self
    {
        if ($statusCode !== null) {
            $this->setStatusCode($statusCode);
        }

        $this->setHeader('Content-Type', 'text/plain; charset=utf-8');
        $this->setContent($text);

        return $this;
    }

    /**
     * Adds the Link header by which clients discover the URL of the Mercure hub.
     *
     * @throws \RuntimeException When Mercure is not configured, is disabled or has no hub URL.
     */
    public function mercure(): self
    {
        return $this->appendHeader('Link', $this->mercureManager()->discoveryLink());
    }

    /**
     * Adds the cookie that lets the browser subscribe to these topics in the Mercure hub, including
     * their private updates. The cookie is limited to the path of the hub.
     *
     * @param array<int, string>|string $topics
     * @param int|null $ttl Seconds that the token and the cookie last; null uses the configured time.
     * @throws \RuntimeException When Mercure is not configured or is disabled, or when its hub URL or
     *                           subscribe key is missing or invalid.
     */
    public function mercureAuthorization(array|string $topics, ?int $ttl = null): self
    {
        $mercureManager = $this->mercureManager();

        return $this->setMercureCookie(
            $mercureManager,
            $mercureManager->subscribeToken($topics, $ttl),
            time() + ($ttl ?? $mercureManager->subscribeJwtTtl()),
        );
    }

    /**
     * Makes the browser drop the cookie of mercureAuthorization(), such as when the user
     * leaves. A copy of its token stays valid until it expires. Does nothing without Mercure.
     */
    public function clearMercureAuthorization(): self
    {
        return $this->mercureManager?->isEnabled() === true
            ? $this->setMercureCookie($this->mercureManager, '', 1)
            : $this;
    }

    private function setMercureCookie(MercureManager $mercureManager, string $token, int $expires): self
    {
        return $this->setCookie(
            'mercureAuthorization',
            $token,
            $expires,
            $mercureManager->hubPath(),
            $mercureManager->authorizationCookieDomain(),
            secure: $mercureManager->shouldUseSecureCookie($this->requestContext),
            sameSite: 'Strict',
        );
    }

    private function mercureManager(): MercureManager
    {
        if ($this->mercureManager === null) {
            throw new \RuntimeException('Mercure manager is not configured.');
        }

        return $this->mercureManager;
    }

    /** Sends the status, the headers, the cookies and the body. Calling it again does nothing. */
    public function send(): void
    {
        if ($this->sent) {
            return;
        }

        // send status code
        http_response_code($this->statusCode);

        // send headers
        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}", true);
        }

        // send cookies
        foreach ($this->cookies as $cookie) {
            header("Set-Cookie: {$cookie}", false);
        }

        // send content
        echo $this->content;

        $this->sent = true;
    }

    /** Whether send() has already sent this response. */
    public function isSent(): bool
    {
        return $this->sent;
    }

    /**
     * The reason phrase of the status, or "Unknown" for the ones the Core does not list, such as 302.
     * It is not part of what send() sends.
     */
    public function getStatusText(): string
    {
        return self::STATUS_TEXTS[$this->statusCode] ?? 'Unknown';
    }
}
