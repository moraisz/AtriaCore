<?php

declare(strict_types=1);

use Atria\Http\Request;
use Atria\Http\Response;
use Atria\Modules\Auth\Data\AuthenticatedPrincipal;
use Atria\Modules\Auth\Exceptions\InvalidCredentialsException;
use Atria\Modules\Auth\Middlewares\AuthMiddleware;

function unreachableRoute(): Response
{
    throw new LogicException('The protected route must not run.');
}

test('a valid login reaches the route with the user in the request', function () {
    $auth = new AuthFixture();
    $userId = $auth->addUser();
    $request = AuthFixture::request(['login_token' => $auth->enter()]);
    $request->setParams(['id' => '42']);

    $result = new AuthMiddleware($auth->manager)->handle(
        $request,
        new Response(),
        function (Request $request, Response $response) use ($userId): Response {
            expect($request->getParam('id'))->toBe('42')
                ->and($request->getAttribute('auth_user_id'))->toBe($userId)
                ->and($request->getAttribute('auth_email'))->toBe('ana@example.com')
                ->and($request->getAttribute('auth_user'))->toBeInstanceOf(AuthenticatedPrincipal::class);

            return $response->text('reached');
        },
    );

    expect($result->getContent())->toBe('reached')
        ->and($result->getCookies())->toBe([]);
});

test('without a login, a client that accepts HTML is redirected', function () {
    $result = new AuthMiddleware(new AuthFixture()->manager)->handle(
        AuthFixture::request(server: ['HTTP_ACCEPT' => 'text/html,application/xhtml+xml,*/*;q=0.8']),
        new Response(),
        unreachableRoute(...),
    );

    expect($result->getStatusCode())->toBe(302)
        ->and($result->getHeader('Location'))->toBe('/login')
        ->and($result->getCookies())->toBe([]);
});

test('without a login, other clients receive 401 in JSON', function (array $server) {
    $result = new AuthMiddleware(new AuthFixture()->manager)->handle(
        AuthFixture::request(server: $server),
        new Response(),
        unreachableRoute(...),
    );

    expect($result->getStatusCode())->toBe(401)
        ->and($result->getHeader('Location'))->toBeNull()
        ->and($result->getHeader('Content-Type'))->toContain('application/json')
        ->and(json_decode($result->getContent(), true))->toBe(['error' => 'Unauthenticated.']);
})->with([
    'JSON' => [['HTTP_ACCEPT' => 'application/json']],
    'anything' => [['HTTP_ACCEPT' => '*/*']],
    'no Accept header' => [[]],
]);

test('a cookie that is no longer valid is cleared', function () {
    $result = new AuthMiddleware(new AuthFixture()->manager)->handle(
        AuthFixture::request(['login_token' => 'revoked']),
        new Response(),
        unreachableRoute(...),
    );

    expect($result->getStatusCode())->toBe(401)
        ->and($result->getCookies())->toHaveCount(1)
        ->and($result->getCookies()[0])->toStartWith('login_token=;');
});

test('an authentication exception of the controller does not end the login', function () {
    $auth = new AuthFixture();
    $userId = $auth->addUser();
    $token = $auth->enter();
    $response = new Response();

    expect(fn() => new AuthMiddleware($auth->manager)->handle(
        AuthFixture::request(['login_token' => $token]),
        $response,
        fn(): Response => throw new InvalidCredentialsException('Wrong password confirmation.'),
    ))->toThrow(InvalidCredentialsException::class, 'Wrong password confirmation.');

    expect($response->getCookies())->toBe([])
        ->and($auth->userIdFor($token))->toBe($userId);
});
