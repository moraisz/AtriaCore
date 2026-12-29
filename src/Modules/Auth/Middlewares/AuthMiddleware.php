<?php

declare(strict_types=1);

namespace Atria\Modules\Auth\Middlewares;

use Atria\Http\AbstractClasses\Middleware;
use Atria\Modules\Auth\AuthManager;
use Atria\Http\Request;
use Atria\Http\Response;

final class AuthMiddleware extends Middleware
{
    public function __construct(private readonly AuthManager $authManager) {}

    public function handle(Request $request, Response $response, callable $next): Response
    {
        $user = $this->authManager->authenticate($request);

        if ($user === null) {
            // The cookie stays: this may be a late response to an old token, and clearing it
            // would end a login made in the meantime
            return $request->acceptsHtml()
                ? $response->redirect($this->authManager->redirectGuestTo())
                : $response->json(['error' => 'Unauthenticated.'], 401);
        }

        $request->setAttribute('auth_user', $user);
        $request->setAttribute('auth_user_id', $user->id);
        $request->setAttribute('auth_email', $user->email);

        return $next($request, $response);
    }
}
