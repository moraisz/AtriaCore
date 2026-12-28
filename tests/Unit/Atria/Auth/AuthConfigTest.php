<?php

declare(strict_types=1);

use Atria\Modules\Auth\AuthConfig;

test('an empty configuration has safe defaults', function () {
    $config = AuthConfig::fromArray([]);

    expect($config->loginCookie)->toBe('login_token')
        ->and($config->cookieSecure)->toBeTrue()
        ->and($config->cookieSameSite)->toBe('Lax')
        ->and($config->redirectGuestTo)->toBe('/login')
        ->and($config->redirectAuthenticatedTo)->toBe('/')
        ->and($config->loginIdleSeconds)->toBe(604800)
        ->and($config->loginMaxSeconds)->toBe(2592000);
});

test('an option from 1.x is refused by name, with what to do about it', function (array $options, string $name) {
    expect(fn() => AuthConfig::fromArray($options))->toThrow(function (InvalidArgumentException $exception) use ($name) {
        expect($exception->getMessage())
            ->toContain("options from 1.x: {$name}.")
            ->toContain('Remove them')
            ->toContain('delete the file')
            ->not->toContain('old-secret');
    });
})->with([
    'driver' => [['driver' => 'standard'], 'driver'],
    'secret' => [['secret' => 'old-secret'], 'secret'],
    'tables' => [['tables' => ['users' => 'people']], 'tables'],
    'null' => [['driver' => null], 'driver'],
    'lifetimes' => [['access_ttl' => 300, 'refresh_ttl' => 86400], 'access_ttl, refresh_ttl'],
    'cookies' => [['cookies' => ['access' => 'a', 'refresh' => 'r']], 'cookies.access, cookies.refresh'],
]);

test('the login limits are configurable', function () {
    $config = AuthConfig::fromArray(['login' => ['idle_seconds' => 3600, 'max_seconds' => 86400]]);

    expect($config->loginIdleSeconds)->toBe(3600)
        ->and($config->loginMaxSeconds)->toBe(86400);
});

test('the time without use can be as long as the maximum', function () {
    $config = AuthConfig::fromArray(['login' => ['idle_seconds' => 86400, 'max_seconds' => 86400]]);

    expect($config->loginIdleSeconds)->toBe(86400);
});

test('invalid login limits are refused', function (mixed $login, string $message) {
    expect(fn() => AuthConfig::fromArray(['login' => $login]))
        ->toThrow(InvalidArgumentException::class, $message);
})->with([
    'not an array' => [3600, 'Auth config login must be an array.'],
    'text' => [['idle_seconds' => '3600'], 'Auth config login.idle_seconds must be an integer.'],
    'null' => [['max_seconds' => null], 'Auth config login.max_seconds must be an integer.'],
    'zero' => [['idle_seconds' => 0], 'Auth config login.idle_seconds must be at least 600'],
    'negative maximum' => [['max_seconds' => -1], 'Auth config login.idle_seconds must not be greater than login.max_seconds.'],
    'shorter than the interval between recorded uses' => [['idle_seconds' => 599], 'Auth config login.idle_seconds must be at least 600'],
    'idle above the maximum' => [
        ['idle_seconds' => 86401, 'max_seconds' => 86400],
        'Auth config login.idle_seconds must not be greater than login.max_seconds.',
    ],
    'maximum below the default idle time' => [
        ['max_seconds' => 86400],
        'Auth config login.idle_seconds must not be greater than login.max_seconds.',
    ],
]);
