<?php

declare(strict_types=1);

namespace Atria\Http\Contracts;

use Atria\Http\Router;

/** A group of routes of the application. The Core loads the classes listed in config/routes.php. */
interface Routes
{
    /**
     * Adds the routes to the router. Called when App::run() loads the configuration: once per
     * worker in worker mode, and on each request without it.
     */
    public static function register(Router $router): void;
}
