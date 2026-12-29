<?php

declare(strict_types=1);

namespace Atria\System;

use Atria\System\Contracts\WorkerRuntime;

/**
 * Talks to FrankenPHP through the functions that it adds to PHP.
 *
 * @internal The WorkerRuntime that App uses by default.
 */
final class FrankenPhpWorkerRuntime implements WorkerRuntime
{
    public function handle(callable $handler): bool
    {
        if (!function_exists('frankenphp_handle_request')) {
            throw new \RuntimeException('FrankenPHP worker runtime is not available.');
        }

        return frankenphp_handle_request($handler);
    }

    public function sendEarlyHints(array $links): void
    {
        if ($links === [] || !function_exists('headers_send') || headers_sent()) {
            return;
        }

        $ownLinks = array_filter(
            headers_list(),
            static fn(string $header): bool => stripos($header, 'Link:') === 0,
        );

        // Without a status code: header() with 103 would send the 103 twice and
        // leave the final response with that status.
        foreach ($links as $link) {
            header("Link: {$link}", false);
        }

        headers_send(103);

        // PHP keeps the headers for the final response. They can only be removed
        // by name, so the ones that were already there are set again.
        header_remove('Link');

        foreach ($ownLinks as $header) {
            header($header, false);
        }
    }
}
