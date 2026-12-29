<?php

declare(strict_types=1);

namespace Atria\Http\Exceptions;

/**
 * The route matched but cannot run, or the 404 page cannot be rendered: a class of the wrong type
 * was given as controller, middleware or service.
 *
 * @internal Thrown by Router when a route or a service it needs is misconfigured.
 */
final class RouteDispatchException extends \RuntimeException {}
