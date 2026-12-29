<?php

declare(strict_types=1);

namespace Atria\Http\AbstractClasses;

use Atria\Http\Request;
use Atria\Http\Response;
use Atria\Modules\View\ViewManager;

/**
 * Base class of the application's controllers. An action is a public method without parameters,
 * named in the route.
 *
 * The container creates the controller, so its constructor can receive services. The request, the
 * response and the view are set after that: use them in the action, not in the constructor.
 */
abstract class Controller
{
    protected Request $request;
    protected Response $response;
    protected ViewManager $view;

    /**
     * Gives the controller the current request.
     *
     * @internal Called by Router before the action.
     */
    final public function setRequest(Request $request): void
    {
        $this->request = $request;
    }

    /**
     * Gives the controller the response that its methods prepare.
     *
     * @internal Called by Router before the action.
     */
    final public function setResponse(Response $response): void
    {
        $this->response = $response;
    }

    /**
     * Gives the controller the service that renders the views.
     *
     * @internal Called by Router before the action.
     */
    final public function setView(ViewManager $view): void
    {
        $this->view = $view;
    }

    /**
     * Renders a view and makes it the body of the response, as HTML.
     *
     * @param array<string, mixed> $data The variables of the view.
     */
    protected function renderView(string $viewPath, array $data = [], int $statusCode = 200): Response
    {
        $view = $this->view;
        $html = $view->render($viewPath, $data);
        return $this->response->html($html, $statusCode);
    }

    /**
     * Prepares a redirect. The URL is not checked: one that comes from the user can lead to another
     * site.
     */
    protected function redirect(string $url, int $statusCode = 302): Response
    {
        return $this->response->redirect($url, $statusCode);
    }

    /**
     * Makes the data the body of the response, encoded as JSON. Data that cannot be encoded gives an
     * empty body, not an error.
     *
     * @param array<mixed> $data
     */
    protected function jsonResponse(array $data, int $statusCode = 200): Response
    {
        return $this->response->json($data, $statusCode);
    }

    /**
     * Adds a cookie to the response, with the arguments of Response::setCookie().
     *
     * @param int $expires Unix timestamp in seconds; 0 keeps the cookie until the browser closes.
     */
    protected function cookie(
        string $name,
        string $value,
        int $expires = 0,
        string $path = '/',
        string $domain = '',
        bool $secure = false,
        bool $httpOnly = true,
        string $sameSite = 'Lax',
    ): void {
        $this->response->setCookie(
            name: $name,
            value: $value,
            expires: $expires,
            path: $path,
            domain: $domain,
            secure: $secure,
            httpOnly: $httpOnly,
            sameSite: $sameSite,
        );
    }
}
