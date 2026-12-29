<?php

declare(strict_types=1);

namespace Atria\Http\AbstractClasses;

use Atria\Http\Request;
use Atria\Http\Response;

/**
 * Base class of the code that runs around a route, such as an access check. The container creates
 * it, so its constructor can receive services.
 */
abstract class Middleware
{
    /**
     * Calls $next to continue to the next middleware or the route, and returns its response, changed
     * or not. Returning a response without calling $next stops the request there.
     *
     * @param callable(Request, Response): Response $next
     */
    abstract public function handle(Request $request, Response $response, callable $next): Response;
}
