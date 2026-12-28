<?php

declare(strict_types=1);

namespace Atria\Modules\Auth\Middlewares;

use Atria\Http\AbstractClasses\Middleware;
use Atria\Modules\Auth\AuthManager;
use Atria\Http\Request;
use Atria\Http\Response;

final class GuestMiddleware extends Middleware
{
    public function __construct(private AuthManager $authManager) {}

    public function handle(Request $request, Response $response, callable $next): Response
    {
        if ($this->authManager->authenticate($request) !== null) {
            return $response->redirect($this->authManager->redirectAuthenticatedTo());
        }

        $this->authManager->clearInvalidCookie($request, $response);

        return $next($request, $response);
    }
}
