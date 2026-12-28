<?php

declare(strict_types=1);

use Atria\Http\Request;
use Atria\Http\Response;
use Atria\Modules\Auth\Middlewares\GuestMiddleware;

test('a visitor without a login reaches the guest route', function () {
    $result = new GuestMiddleware(new AuthFixture()->manager)->handle(
        AuthFixture::request(),
        new Response(),
        fn(Request $request, Response $response): Response => $response->text('guest'),
    );

    expect($result->getContent())->toBe('guest')
        ->and($result->getCookies())->toBe([]);
});

test('an authenticated user is redirected away from the guest route', function () {
    $auth = new AuthFixture();
    $auth->addUser();

    $result = new GuestMiddleware($auth->manager)->handle(
        AuthFixture::request(['login_token' => $auth->enter()]),
        new Response(),
        fn(): Response => throw new LogicException('The guest route must not run.'),
    );

    expect($result->getStatusCode())->toBe(302)
        ->and($result->getHeader('Location'))->toBe('/')
        ->and($result->getCookies())->toBe([]);
});

test('a cookie that is no longer valid is cleared and the guest route opens', function () {
    $result = new GuestMiddleware(new AuthFixture()->manager)->handle(
        AuthFixture::request(['login_token' => 'revoked']),
        new Response(),
        fn(Request $request, Response $response): Response => $response->text('guest'),
    );

    expect($result->getContent())->toBe('guest')
        ->and($result->getCookies())->toHaveCount(1)
        ->and($result->getCookies()[0])->toStartWith('login_token=;');
});
