<?php

declare(strict_types=1);

namespace Atria\Http\Contracts;

use Atria\Http\Router;

/** A group of routes of the application. The Core loads the classes listed in config/routes.php. */
interface Routes
{
    /** Adds the routes to the router. Called once, when the application boots, and not on each request. */
    public static function register(Router $router): void;
}
