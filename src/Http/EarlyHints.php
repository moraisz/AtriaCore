<?php

declare(strict_types=1);

namespace Atria\Http;

use Atria\System\Contracts\WorkerRuntime;
use InvalidArgumentException;

/**
 * Sends the assets of a page in a 103 response, before the page is ready.
 *
 * @internal Created by Config and used by Router.
 */
final class EarlyHints
{
    private const LINK_PARAMETERS = [
        'style' => 'rel=preload; as=style',
        'script' => 'rel=preload; as=script',
        'font' => 'rel=preload; as=font; crossorigin',
        'module' => 'rel=modulepreload',
    ];

    /** @param array<string, string> $links The global hints, built by links(). */
    public function __construct(
        private readonly array $links,
        private readonly WorkerRuntime $runtime,
    ) {}

    /**
     * Turns a map of path to asset type into Link header values, keyed by path.
     *
     * @param array<mixed> $assets
     * @return array<string, string>
     * @throws InvalidArgumentException When a path is not a valid URL or a type is unknown.
     */
    public static function links(array $assets): array
    {
        $links = [];

        foreach ($assets as $path => $type) {
            // Only characters that are valid in a URL: anything else could close
            // the <...> of the link or start another header.
            if (!is_string($path) || preg_match('~^(?:/|https?://)[^\x00-\x20"<>\\\\^`{|}\x7F-\xFF]*$~D', $path) !== 1) {
                throw new InvalidArgumentException(sprintf(
                    'Invalid early hint path %s: use a path starting with "/" or an http(s) URL, percent-encoded.',
                    json_encode((string) $path, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
                ));
            }

            if (!is_string($type) || !isset(self::LINK_PARAMETERS[$type])) {
                throw new InvalidArgumentException(sprintf(
                    'Invalid early hint type "%s" for "%s": use style, script, font or module.',
                    is_string($type) ? $type : get_debug_type($type),
                    $path,
                ));
            }

            $links[$path] = "<{$path}>; " . self::LINK_PARAMETERS[$type];
        }

        return $links;
    }

    /**
     * Sends the hints when the request is for a page and the protocol handles a
     * 103 well: some HTTP/1.1 clients take it for the final response.
     *
     * @param array<string, string>|null $routeLinks Built by links(). They are added to
     *     the global ones and win over them; an empty list turns the hints off.
     */
    public function send(Request $request, ?array $routeLinks = null): void
    {
        $links = $routeLinks === [] ? [] : array_replace($this->links, $routeLinks ?? []);

        if (
            $links === []
            || $request->getMethod() !== 'GET'
            || !$request->acceptsHtml()
            || preg_match('~^HTTP/[23]~', $request->getProtocol()) !== 1
        ) {
            return;
        }

        $this->runtime->sendEarlyHints(array_values($links));
    }
}
