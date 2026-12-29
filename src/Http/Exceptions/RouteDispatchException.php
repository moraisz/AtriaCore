<?php

declare(strict_types=1);

namespace Atria\Http\Exceptions;

/**
 * @internal Thrown by Router when a route or a service it needs is misconfigured.
 */
final class RouteDispatchException extends \RuntimeException {}
