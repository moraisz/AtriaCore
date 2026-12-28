<?php

declare(strict_types=1);

use Atria\Http\Exceptions\RouteDispatchException;
use Atria\Http\HttpExceptionHandler;
use Atria\Http\Exceptions\HttpException;
use Atria\Http\Request;
use Atria\Modules\Mercure\Exceptions\MercureTransportException;

function exceptionHandlerRequest(string $method, string $path, bool $json = false, ?string $referer = null): Request
{
    $request = new Request();
    $reflection = new ReflectionClass($request);
    $reflection->getProperty('method')->setValue($request, $method);
    $reflection->getProperty('path')->setValue($request, $path);
    $server = $json ? ['HTTP_CONTENT_TYPE' => 'application/json'] : [];
    if ($referer !== null) {
        $server['HTTP_REFERER'] = $referer;
    }
    $reflection->getProperty('server')->setValue($request, $server);

    return $request;
}

function exceptionHandler(): HttpExceptionHandler
{
    return new HttpExceptionHandler();
}

test('form http exception stores flash error and redirects back to form', function () {
    unset($_SESSION['error']);

    $response = exceptionHandler()->handle(
        new HttpException('Invalid credentials.', 401),
        exceptionHandlerRequest('POST', '/login'),
    );

    expect($response->getStatusCode())->toBe(302);
    expect($response->getHeader('Location'))->toBe('/login');
    expect($_SESSION['error'])->toBe('Invalid credentials.');
});

test('logout form error redirects to the referring page instead of GET logout', function () {
    $response = exceptionHandler()->handle(
        new HttpException('Refused.', 403),
        exceptionHandlerRequest('POST', '/logout', false, 'https://atria.test/'),
    );

    expect($response->getStatusCode())->toBe(302);
    expect($response->getHeader('Location'))->toBe('/');
});

test('form error never redirects to another site', function (string $path, string $referer, string $location) {
    $response = exceptionHandler()->handle(
        new HttpException('Refused.', 422),
        exceptionHandlerRequest('POST', $path, false, $referer),
    );

    expect($response->getHeader('Location'))->toBe($location);
})->with([
    'referer with a leading double slash' => ['/login', 'https://atria.test//evil.test', '/login'],
    'referer with a backslash' => ['/login', 'https://atria.test/\\evil.test', '/login'],
    'referer with an inner double slash' => ['/login', 'https://atria.test/.//evil.test', '/login'],
    'referer with an inner backslash' => ['/login', 'https://atria.test/a\\b', '/login'],
    'request path with a backslash' => ['/\\evil.test', '', '/'],
    'request path with a double slash' => ['//evil.test', '', '/'],
    'safe referer' => ['/login', 'https://atria.test/account/edit?x=//evil.test', '/account/edit'],
]);

test('json http exception keeps its status and does not create flash error', function () {
    unset($_SESSION['error']);

    $response = exceptionHandler()->handle(
        new HttpException('Invalid credentials.', 401),
        exceptionHandlerRequest('POST', '/login', true),
    );

    expect($response->getStatusCode())->toBe(401);
    expect($response->getHeader('Content-Type'))->toBe('application/json');
    expect($_SESSION)->not->toHaveKey('error');
});

test('unexpected exception returns generic internal server error', function () {
    $response = exceptionHandler()->handle(new RuntimeException('secret details'), null);

    expect($response->getStatusCode())->toBe(500);
    expect($response->getContent())->not->toContain('secret details');
});

test('route dispatch exception returns generic internal server error', function () {
    $response = exceptionHandler()->handle(
        new RouteDispatchException('Invalid controller'),
        exceptionHandlerRequest('GET', '/broken', true),
    );

    expect($response->getStatusCode())->toBe(500);
    expect($response->getContent())->not->toContain('Invalid controller');
});

test('mercure transport exception returns a 502 json response', function () {
    $response = exceptionHandler()->handle(
        new MercureTransportException('Hub unavailable'),
        exceptionHandlerRequest('POST', '/mercure/publish', true),
    );

    expect($response->getStatusCode())->toBe(502)
        ->and($response->getHeader('Content-Type'))->toBe('application/json')
        ->and($response->getContent())->toContain('Hub unavailable');
});
