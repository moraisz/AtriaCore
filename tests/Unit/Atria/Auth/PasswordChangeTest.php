<?php

declare(strict_types=1);

use Atria\Database\Exceptions\QueryException;
use Atria\Modules\Auth\Exceptions\AuthenticationException;
use Atria\Modules\Auth\Exceptions\InvalidCredentialsException;
use Atria\Modules\Auth\Exceptions\InvalidPasswordException;
use Atria\Modules\Auth\Exceptions\TooManyAttemptsException;

const NEW_PASSWORD = 'twelve chars';

test('changing the password keeps the current login and ends the others of that user', function () {
    $auth = new AuthFixture();
    $userId = $auth->addUser();
    $otherUserId = $auth->addUser('bia@example.com');
    $current = $auth->enter();
    $other = $auth->enter();
    $otherUser = $auth->enter('bia@example.com');

    $auth->changePassword($current, 'secret', NEW_PASSWORD);

    expect($auth->userIdFor($current))->toBe($userId)
        ->and($auth->userIdFor($other))->toBeNull()
        ->and($auth->userIdFor($otherUser))->toBe($otherUserId)
        ->and($auth->userIdFor($auth->enter(password: NEW_PASSWORD)))->toBe($userId)
        ->and($auth->userIdFor($auth->enter('bia@example.com')))->toBe($otherUserId)
        ->and(fn() => $auth->enter())->toThrow(InvalidCredentialsException::class);
});

test('a refused change leaves the password and the logins as they were', function (string $current, string $new, string $exception) {
    $auth = new AuthFixture();
    $userId = $auth->addUser();
    $tokens = [$auth->enter(), $auth->enter()];

    expect(fn() => $auth->changePassword($tokens[0], $current, $new))->toThrow($exception)
        ->and(array_map($auth->userIdFor(...), $tokens))->toBe([$userId, $userId])
        ->and($auth->userIdFor($auth->enter()))->toBe($userId);
})->with([
    'wrong current password' => ['wrong', NEW_PASSWORD, InvalidCredentialsException::class],
    'short new password' => ['secret', 'elevenchars', InvalidPasswordException::class],
    'new password above what bcrypt reads' => ['secret', str_repeat('a', 73), InvalidPasswordException::class],
]);

test('if the other logins cannot be ended, the password does not change', function () {
    $auth = new AuthFixture();
    $userId = $auth->addUser();
    $current = $auth->enter();
    $others = [$auth->enter(), $auth->enter()];
    // The first of the others can be deleted, the second cannot
    $auth->query()->statement(
        "CREATE TRIGGER refuse BEFORE DELETE ON logins WHEN OLD.id = 3 BEGIN SELECT RAISE(ABORT, 'refused'); END",
    );

    expect(fn() => $auth->changePassword($current, 'secret', NEW_PASSWORD))->toThrow(QueryException::class)
        ->and(array_map($auth->userIdFor(...), $others))->toBe([$userId, $userId])
        ->and($auth->userIdFor($auth->enter()))->toBe($userId);
});

test('wrong current passwords share the limit of the login attempts', function () {
    $auth = new AuthFixture(new CountingHasher());
    $auth->addUser();
    $token = $auth->enter();
    $auth->fail(3);
    foreach ([1, 2] as $_) {
        expect(fn() => $auth->changePassword($token, 'wrong', NEW_PASSWORD))->toThrow(InvalidCredentialsException::class);
    }

    expect(fn() => $auth->changePassword($token, 'secret', NEW_PASSWORD))->toThrow(TooManyAttemptsException::class)
        ->and($auth->refusal())->toBeInstanceOf(TooManyAttemptsException::class);

    $auth->changePassword($token, 'secret', NEW_PASSWORD, ip: '192.0.2.2');
    expect($auth->enter(password: NEW_PASSWORD, ip: '192.0.2.2'))->not->toBe('');
});

test('the other logins can be ended without changing the password', function () {
    $auth = new AuthFixture();
    $userId = $auth->addUser();
    $otherUserId = $auth->addUser('bia@example.com');
    $current = $auth->enter();
    $others = [$auth->enter(), $auth->enter()];
    $otherUser = $auth->enter('bia@example.com');

    $auth->manager->logoutOthers(AuthFixture::request(['login_token' => $current]));

    expect($auth->userIdFor($current))->toBe($userId)
        ->and(array_map($auth->userIdFor(...), $others))->toBe([null, null])
        ->and($auth->userIdFor($otherUser))->toBe($otherUserId)
        ->and($auth->userIdFor($auth->enter()))->toBe($userId);
});

test('all the logins of a user can be ended without changing the password', function () {
    $auth = new AuthFixture();
    $userId = $auth->addUser();
    $otherUserId = $auth->addUser('bia@example.com');
    $tokens = [$auth->enter(), $auth->enter()];
    $otherUser = $auth->enter('bia@example.com');

    $auth->manager->logoutEverywhere($userId);

    expect(array_map($auth->userIdFor(...), $tokens))->toBe([null, null])
        ->and($auth->userIdFor($otherUser))->toBe($otherUserId)
        ->and($auth->userIdFor($auth->enter()))->toBe($userId);
});

test('a login that is no longer valid can neither change the password nor end logins', function () {
    $auth = new AuthFixture();
    $userId = $auth->addUser();
    $ended = $auth->enter();
    $auth->manager->logoutEverywhere($userId);
    $valid = $auth->enter();

    expect(fn() => $auth->changePassword($ended, 'secret', NEW_PASSWORD))->toThrow(AuthenticationException::class, 'Unauthenticated.')
        ->and(fn() => $auth->manager->logoutOthers(AuthFixture::request(['login_token' => $ended])))
        ->toThrow(AuthenticationException::class, 'Unauthenticated.')
        ->and(fn() => $auth->manager->logoutOthers(AuthFixture::request()))->toThrow(AuthenticationException::class)
        ->and($auth->userIdFor($valid))->toBe($userId)
        ->and($auth->userIdFor($auth->enter()))->toBe($userId);
});
