<?php

declare(strict_types=1);

use Atria\Http\Exceptions\RouteDispatchException;
use Atria\Http\HttpExceptionHandler;
use Atria\Http\Exceptions\HttpException;
use Atria\Http\Request;
use Atria\Modules\Auth\Exceptions\TooManyAttemptsException;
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

beforeEach(function () {
    $this->errorLog = (string) tempnam(sys_get_temp_dir(), 'atria-error-log-');
    $this->previousErrorLog = (string) ini_set('error_log', $this->errorLog);
});

afterEach(function () {
    ini_set('error_log', $this->previousErrorLog);
    unlink($this->errorLog);
});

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

test('too many attempts answer 429 with Retry-After, and a form returns with the message', function () {
    unset($_SESSION['error']);
    $exception = new TooManyAttemptsException(890);

    $json = exceptionHandler()->handle($exception, exceptionHandlerRequest('POST', '/login', true));

    expect($json->getStatusCode())->toBe(429)
        ->and($json->getHeader('Retry-After'))->toBe('890')
        ->and($_SESSION['error'] ?? null)->toBeNull();

    // On a redirect the header would delay the page with the message
    $form = exceptionHandler()->handle($exception, exceptionHandlerRequest('POST', '/login'));

    expect($form->getHeader('Location'))->toBe('/login')
        ->and($form->getHeader('Retry-After'))->toBeNull()
        ->and($_SESSION['error'])->toBe('Too many attempts. Try again in 15 minutes.');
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

test('mercure transport exception returns a generic 502 json response', function () {
    $response = exceptionHandler()->handle(
        new MercureTransportException('Hub unavailable'),
        exceptionHandlerRequest('POST', '/mercure/publish', true),
    );

    expect($response->getStatusCode())->toBe(502)
        ->and($response->getHeader('Content-Type'))->toBe('application/json')
        ->and($response->getContent())->toBe('{"error":"Bad Gateway"}')
        ->and(file_get_contents($this->errorLog))->toContain('Hub unavailable');
});

test('server error is logged with class, message, file, line and trace', function () {
    $exception = new RuntimeException('secret details');

    exceptionHandler()->handle($exception, null);

    expect(file_get_contents($this->errorLog))
        ->toContain('RuntimeException: secret details in ' . __FILE__ . ':' . $exception->getLine())
        ->toContain('#0 ');
});

test('logged trace has the calls without their arguments', function () {
    $previousSetting = ini_set('zend.exception_ignore_args', '0');
    $failing = static fn(string $password): never => throw new RuntimeException('Expected failure.');

    try {
        $failing('argument-secret');
    } catch (RuntimeException $exception) {
        expect($exception->getTrace()[0]['args'])->toBe(['argument-secret']);
        exceptionHandler()->handle($exception, null);
    } finally {
        ini_set('zend.exception_ignore_args', (string) $previousSetting);
    }

    expect(file_get_contents($this->errorLog))
        ->toContain('{closure')
        ->not->toContain('argument-secret');
});

test('logged server error includes the exceptions that caused it', function () {
    $cause = new LogicException('Original cause.');

    exceptionHandler()->handle(new RuntimeException('Wrapper.', previous: $cause), null);

    expect(file_get_contents($this->errorLog))
        ->toContain('RuntimeException: Wrapper.')
        ->toContain('Caused by LogicException: Original cause. in ' . __FILE__ . ':' . $cause->getLine());
});

test('client error is not logged', function () {
    exceptionHandler()->handle(new HttpException('Not found.', 404), exceptionHandlerRequest('GET', '/missing'));
    exceptionHandler()->handle(new HttpException('Invalid.', 422), exceptionHandlerRequest('POST', '/form'));

    expect(file_get_contents($this->errorLog))->toBe('');
});

test('server error thrown as http exception is logged and hidden, also in a form', function (string $method) {
    unset($_SESSION['error']);

    $response = exceptionHandler()->handle(
        new HttpException('secret details', 503),
        exceptionHandlerRequest($method, '/form'),
    );

    expect($response->getStatusCode())->toBe(503)
        ->and($response->getContent())->toBe('{"error":"Service Unavailable"}')
        ->and($_SESSION)->not->toHaveKey('error')
        ->and(file_get_contents($this->errorLog))->toContain('secret details');
})->with(['GET', 'POST']);
