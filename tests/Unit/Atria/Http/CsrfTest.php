<?php

declare(strict_types=1);

use Atria\Http\AbstractClasses\Middleware;
use Atria\Http\CrossSiteCheck;
use Atria\Http\Request;
use Atria\Http\Response;
use Atria\Http\Router;
use Atria\System\Container;

final class CsrfTestProbe extends Middleware
{
    public static int $calls = 0;

    public function handle(Request $request, Response $response, callable $next): Response
    {
        ++self::$calls;

        return $next($request, $response);
    }
}

/** @param array<string, string> $headers */
function csrfRequest(string $method, array $headers, string $path = '/action'): Request
{
    $_SERVER = ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $path, 'HTTP_HOST' => 'app.test'];
    foreach ($headers as $name => $value) {
        $_SERVER[$name === 'HTTPS' ? $name : 'HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return Request::createFromGlobals();
}

/** @param array<string, string> $headers */
function csrfDispatch(string $method, array $headers, string $path = '/action'): Response
{
    $callback = static function (Request $request, Response $response): Response {
        ++CsrfTestProbe::$calls;

        return $response->json(['ok' => true]);
    };
    $router = new Router(new Container());
    $router->get('/action', $callback);
    foreach (['post', 'put', 'delete'] as $register) {
        $router->$register('/action', $callback, [CsrfTestProbe::class]);
        $router->$register('/open', $callback, [CsrfTestProbe::class], csrf: false);
    }

    return $router->run(csrfRequest($method, $headers, $path));
}

beforeEach(function () {
    CsrfTestProbe::$calls = 0;
});

afterEach(function () {
    $_SERVER = [];
});

test('every Sec-Fetch-Site value is accepted or refused', function (string $site, int $status) {
    expect(csrfDispatch('POST', ['Sec-Fetch-Site' => $site])->getStatusCode())->toBe($status);
})->with([
    ['same-origin', 200],
    ['none', 200],
    ['same-site', 403],
    ['cross-site', 403],
    ['unknown', 403],
    ['', 403],
]);

test('Sec-Fetch-Site decides even when Origin says otherwise', function () {
    expect(csrfDispatch('POST', ['Sec-Fetch-Site' => 'cross-site', 'Origin' => 'http://app.test'])->getStatusCode())->toBe(403)
        ->and(csrfDispatch('POST', ['Sec-Fetch-Site' => 'same-origin', 'Origin' => 'null'])->getStatusCode())->toBe(200);
});

test('without Sec-Fetch-Site, Origin must have the host and port of the request', function (string $origin, array $server, int $status) {
    expect(csrfDispatch('POST', ['Origin' => $origin, ...$server])->getStatusCode())->toBe($status);
})->with([
    'same' => ['http://app.test', [], 200],
    'same over HTTPS' => ['https://app.test', ['HTTPS' => 'on'], 200],
    'same with a port' => ['http://app.test:8080', ['Host' => 'app.test:8080'], 200],
    'explicit default port' => ['https://app.test', ['HTTPS' => 'on', 'Host' => 'app.test:443'], 200],
    'host in another case' => ['http://app.test', ['Host' => 'APP.test'], 200],
    'IPv6' => ['http://[::1]:8080', ['Host' => '[::1]:8080'], 200],
    'another host' => ['http://evil.test', [], 403],
    'a subdomain' => ['http://sub.app.test', [], 403],
    'host as a prefix' => ['http://app.test.evil.test', [], 403],
    'host as the user' => ['http://app.test@evil.test', [], 403],
    'another port' => ['http://app.test:8080', [], 403],
    'default port against another' => ['http://app.test', ['Host' => 'app.test:8080'], 403],
    'HTTP page posting to HTTPS' => ['http://app.test', ['HTTPS' => 'on'], 403],
    'null' => ['null', [], 403],
    'empty' => ['', [], 403],
    'invalid' => ['http://', [], 403],
    'request without a host' => ['http://app.test', ['Host' => ''], 403],
]);

test('a request without both headers is accepted', function () {
    expect(csrfDispatch('POST', [])->getStatusCode())->toBe(200);
});

test('every method that changes state is checked without configuring the route', function (string $method) {
    expect(csrfDispatch($method, ['Sec-Fetch-Site' => 'cross-site'])->getStatusCode())->toBe(403);
})->with(['POST', 'PUT', 'DELETE']);

test('a cross-site GET is accepted', function () {
    expect(csrfDispatch('GET', ['Sec-Fetch-Site' => 'cross-site'])->getStatusCode())->toBe(200);
});

test('only GET, HEAD and OPTIONS are left unchecked', function (string $method, bool $allowed) {
    expect(CrossSiteCheck::allows(csrfRequest($method, ['Sec-Fetch-Site' => 'cross-site'])))->toBe($allowed);
})->with([['GET', true], ['HEAD', true], ['OPTIONS', true], ['PATCH', false], ['ANYTHING', false]]);

test('a route with csrf: false accepts requests from another site', function (string $method) {
    expect(csrfDispatch($method, ['Sec-Fetch-Site' => 'cross-site'], '/open')->getStatusCode())->toBe(200)
        ->and(csrfDispatch($method, ['Origin' => 'https://evil.test'], '/open')->getStatusCode())->toBe(200);
})->with(['POST', 'PUT', 'DELETE']);

test('a refusal is a plain 403 that runs nothing and starts no session', function () {
    $_SESSION = [];
    $response = csrfDispatch('POST', ['Sec-Fetch-Site' => 'cross-site', 'Referer' => 'https://evil.test/form']);

    expect($response->getStatusCode())->toBe(403)
        ->and($response->getHeader('Location'))->toBeNull()
        ->and(CsrfTestProbe::$calls)->toBe(0)
        ->and(session_status())->toBe(PHP_SESSION_NONE)
        ->and($_SESSION)->toBe([]);
});
