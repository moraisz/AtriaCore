<?php

declare(strict_types=1);

namespace Atria\Http;

/**
 * Tells whether a request that changes state came from another site (CSRF), by the
 * headers that browsers send and a page cannot change.
 *
 * @internal Used by Router.
 */
final class CrossSiteCheck
{
    private const array SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    /**
     * Whether the request may proceed. GET, HEAD and OPTIONS always may. The others may when
     * Sec-Fetch-Site says the request came from the same origin or directly from the user or, without
     * that header, when Origin is absent or matches the Host.
     */
    public static function allows(Request $request): bool
    {
        if (in_array($request->getMethod(), self::SAFE_METHODS, true)) {
            return true;
        }

        $site = $request->getHeader('Sec-Fetch-Site');

        if ($site !== null) {
            // "none" is a request the user made directly, not from a page
            return $site === 'same-origin' || $site === 'none';
        }

        $origin = $request->getHeader('Origin');

        // Without both headers it is not a current browser, so it has no cookies of a victim
        return $origin === null || self::isOwnOrigin($origin, $request);
    }

    private static function isOwnOrigin(string $origin, Request $request): bool
    {
        $scheme = parse_url($origin, PHP_URL_SCHEME);
        $from = self::hostAndPort($origin, $scheme === 'https');
        $to = self::hostAndPort('//' . ($request->getHeader('Host') ?? ''), $request->isSecure());

        return $from !== null && $from === $to;
    }

    /** @return array{string, int}|null */
    private static function hostAndPort(string $url, bool $secure): ?array
    {
        $parts = parse_url($url);

        if (!is_array($parts) || !isset($parts['host'])) {
            return null;
        }

        return [strtolower($parts['host']), $parts['port'] ?? ($secure ? 443 : 80)];
    }
}
