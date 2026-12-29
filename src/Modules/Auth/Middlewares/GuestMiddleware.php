<?php

declare(strict_types=1);

namespace Atria\Modules\Auth\Middlewares;

use Atria\Http\AbstractClasses\Middleware;
use Atria\Modules\Auth\AuthManager;
use Atria\Http\Request;
use Atria\Http\Response;

/**
 * Lets only requests without a valid login reach the route, such as the login page. The others
 * are redirected to `redirect_authenticated_to`.
 */
final class GuestMiddleware extends Middleware
{
    public function __construct(private readonly AuthManager $authManager) {}

    public function handle(Request $request, Response $response, callable $next): Response
    {
        if ($this->authManager->authenticate($request) !== null) {
            return $response->redirect($this->authManager->redirectAuthenticatedTo());
        }

        return $next($request, $response);
    }
}
